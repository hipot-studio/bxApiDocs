<?php

namespace Bitrix\Rest\V3\Schema;

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Dto\Generator;
use Bitrix\Rest\V3\Exception\Internal\InternalException;

final class SchemaManager
{
	private const ROUTING_CACHE_KEY = 'rest.v3.SchemaManager.routing.cache.key';
	private const METHOD_DESCRIPTIONS_CACHE_KEY = 'rest.v3.SchemaManager.methodDescriptions.cache.key';

	private ControllerDataManager $controllerDataManager;

	/**
	 * Modules left out of the bulk consumers until the end of the request.
	 *
	 * @var array<string, true>
	 */
	private array $unavailableModules = [];

	/**
	 * Deadline of the method descriptions read or collected in this request; null for complete ones.
	 */
	private ?int $methodDescriptionsRebuildAfter = null;

	public function __construct()
	{
		$this->controllerDataManager = ServiceLocator::getInstance()->get(ControllerDataManager::class);
	}

	public function getRouteAliases(): array
	{
		$routes = CacheManager::get(self::ROUTING_CACHE_KEY);
		if ($routes === null)
		{
			$modulesConfig = ServiceLocator::getInstance()->get(ModuleManager::class)->getConfigs();

			foreach ($modulesConfig as $moduleConfig)
			{
				if (empty($moduleConfig->routes))
				{
					continue;
				}

				foreach ($moduleConfig->routes as $route => $routeMethod)
				{
					$routes[$route] = strtolower($routeMethod);
				}
			}

			CacheManager::set(self::ROUTING_CACHE_KEY, $routes);
		}

		return $routes;
	}

	/**
	 * @return MethodDescription[]
	 */
	public function getMethodDescriptions(): array
	{
		$cachedMethodDescriptions = $this->readCachedMethodDescriptions(CacheManager::get(
			self::METHOD_DESCRIPTIONS_CACHE_KEY,
			CacheManager::SCHEMA_TTL,
		));
		$methodDescriptions = $cachedMethodDescriptions['methods'] ?? null;
		$this->methodDescriptionsRebuildAfter = $cachedMethodDescriptions['rebuildAfter'] ?? null;
		if ($methodDescriptions === null)
		{
			$methodDescriptions = [];
			$batchMethodDescription = new MethodDescription(
				module: 'rest',
				controllerFqcn: null,
				method: 'execute',
				dtoFqcn: null,
				scopes: [\CRestUtil::GLOBAL_SCOPE, 'rest', 'rest.batch'],
				actionUri: 'batch',
				title: new LocalizableMessage(code: 'REST_V3_SCHEMA_SCHEMAMANAGER_BATCH_ACTION_TITLE', phraseSrcFile: __FILE__),
				description: new LocalizableMessage(code: 'REST_V3_SCHEMA_SCHEMAMANAGER_BATCH_ACTION_DESCRIPTION', phraseSrcFile: __FILE__),
			);

			$methodDescriptions[$batchMethodDescription->actionUri] = $batchMethodDescription;

			$controllersData = $this->controllerDataManager->getData()['byName'];

			/** @var ControllerData $controllerData */
			foreach ($controllersData as $controllerData)
			{
				foreach ($controllerData->getMethods() as $methodDescription)
				{
					$methodDescriptions[$methodDescription->actionUri] = $methodDescription;
				}
			}

			foreach ($methodDescriptions as $methodDescription)
			{
				CacheManager::set($this->getActionCacheKey($methodDescription->actionUri), $methodDescription, CacheManager::SCHEMA_TTL);
			}
			$this->methodDescriptionsRebuildAfter = $this->controllerDataManager->getRebuildAfter();
			CacheManager::set(
				self::METHOD_DESCRIPTIONS_CACHE_KEY,
				[
					'methods' => $methodDescriptions,
					'rebuildAfter' => $this->methodDescriptionsRebuildAfter,
				],
				CacheManager::SCHEMA_TTL,
			);
		}

		// methods cached before a module failed to be included to restore the schema in this request
		$skippedModules = $this->controllerDataManager->getUnavailableModules();
		if ($skippedModules !== [])
		{
			$methodDescriptions = array_filter(
				$methodDescriptions,
				static fn(MethodDescription $method): bool => !in_array($method->module, $skippedModules, true),
			);
		}

		return $methodDescriptions;
	}

	/**
	 * Returns null when the methods have to be collected from the schema: nothing is cached,
	 * or they were cached from a schema without failed modules and its deadline has passed.
	 * A plain map of methods is a value cached before the deadline was tracked and is read as complete.
	 *
	 * @return array{methods: array<string, MethodDescription>, rebuildAfter: ?int}|null
	 */
	private function readCachedMethodDescriptions(mixed $cacheData): ?array
	{
		if (!is_array($cacheData))
		{
			return null;
		}

		if (!is_array($cacheData['methods'] ?? null))
		{
			return ['methods' => $cacheData, 'rebuildAfter' => null];
		}

		$rebuildAfter = $cacheData['rebuildAfter'] ?? null;
		if ($rebuildAfter !== null && (!is_int($rebuildAfter) || $rebuildAfter <= time()))
		{
			return null;
		}

		return ['methods' => $cacheData['methods'], 'rebuildAfter' => $rebuildAfter];
	}

	/**
	 * Returns the time after which a cache that a bulk consumer builds in this request has to be built again,
	 * or null for a cache built from complete data. The deadlines of the method descriptions and of the schema
	 * loaded in this request limit any such cache. A module left out of the bulk consumers in this request
	 * limits it to the partial schema TTL: any module, or the given one for a cache that depends on it alone.
	 */
	public function getDerivedCacheRebuildAfter(?string $moduleId = null): ?int
	{
		$deadlines = array_filter(
			[$this->methodDescriptionsRebuildAfter, $this->controllerDataManager->getRebuildAfter()],
			static fn(?int $deadline): bool => $deadline !== null,
		);
		$isModuleDropped = $moduleId === null
			? $this->unavailableModules !== []
			: isset($this->unavailableModules[$moduleId])
		;
		if ($isModuleDropped)
		{
			$deadlines[] = time() + CacheManager::PARTIAL_SCHEMA_TTL;
		}

		return $deadlines === [] ? null : min($deadlines);
	}

	public function getMethodDescription(string $actionUri): ?MethodDescription
	{
		$actionCacheKey = $this->getActionCacheKey($actionUri);
		$methodDescription = CacheManager::get($actionCacheKey, CacheManager::SCHEMA_TTL);
		if ($methodDescription === null)
		{
			$methodDescription = $this->getMethodDescriptions()[$actionUri] ?? null;
			if ($methodDescription !== null)
			{
				// the entry can expire before the full schema, restore it so the next lookup skips the schema
				CacheManager::set($actionCacheKey, $methodDescription, CacheManager::SCHEMA_TTL);
			}
		}

		if ($methodDescription !== null && $this->isModuleUnavailable($methodDescription->module))
		{
			return null;
		}

		return $methodDescription;
	}

	public function getControllerDataByName(string $name): ?ControllerData
	{
		return $this->controllerDataManager->getByName($name);
	}

	public function getControllersByModules(): array
	{
		return $this->controllerDataManager->getData()['byModule'] ?? [];
	}

	/**
	 * Materializes eval-generated DTO classes for trusted bulk consumers
	 * (documentation, scope list). Must not be called from pre-auth method lookup.
	 *
	 * @param MethodDescription[] $methodDescriptions
	 */
	public function ensureGeneratedDtoClassesLoadedFromMethodDescriptions(array $methodDescriptions): void
	{
		try
		{
			$trustedRootsByModule = $this->getTrustedDtoRootsByModule($methodDescriptions);
			if ($trustedRootsByModule === [])
			{
				return;
			}

			$requiredDtos = $this->controllerDataManager->getRequiredGeneratedDtosByModule($trustedRootsByModule);
			foreach ($requiredDtos as $generatedDto)
			{
				Generator::generateByDto($generatedDto);
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			throw new InternalException($exception);
		}
	}

	/**
	 * Materializes eval-generated DTO classes for trusted bulk consumers module by module.
	 * Every module of the list passes the gate of {@see tryIncludeModule()} first. A module that is not included
	 * or whose classes cannot be prepared is left out with all its methods, the other modules are prepared
	 * as usual. Must not be called from pre-auth method lookup.
	 *
	 * @param array<string, MethodDescription> $methodDescriptions
	 * @return array<string, MethodDescription> the given methods with their keys, without those of dropped modules
	 */
	public function ensureGeneratedDtoClassesLoadedByModule(array $methodDescriptions): array
	{
		$trustedRootsByModule = $this->getTrustedDtoRootsByModule($methodDescriptions);
		$moduleIds = array_unique(array_map(
			static fn(MethodDescription $methodDescription): string => $methodDescription->module,
			$methodDescriptions,
		));

		$droppedModules = [];
		foreach ($moduleIds as $moduleId)
		{
			if (
				!$this->tryIncludeModule($moduleId)
				|| !$this->prepareModuleGeneratedDtos($moduleId, $trustedRootsByModule[$moduleId] ?? [])
			)
			{
				$droppedModules[$moduleId] = true;
			}
		}

		if ($droppedModules === [])
		{
			return $methodDescriptions;
		}

		return array_filter(
			$methodDescriptions,
			static fn(MethodDescription $method): bool => !isset($droppedModules[$method->module]),
		);
	}

	/**
	 * Includes a module before a bulk consumer calls its code. Returns false for a module that is not included
	 * and for a module left out earlier in this request. A module that throws while it is included is logged
	 * and left out until the end of the request: the loader would count it as loaded on the next attempt.
	 */
	public function tryIncludeModule(string $moduleId): bool
	{
		if ($this->isModuleUnavailable($moduleId))
		{
			return false;
		}

		try
		{
			return Loader::includeModule($moduleId);
		}
		catch (\Throwable $exception)
		{
			$this->markModuleUnavailable($moduleId, SchemaIsolationException::STAGE_MODULE, null, $exception);

			return false;
		}
	}

	/**
	 * Leaves a module out of the bulk consumers until the end of the request.
	 * Only the first failure of the module in the request is logged.
	 */
	public function markModuleUnavailable(
		string $moduleId,
		string $stage,
		?string $sourceClass,
		\Throwable $cause,
	): void
	{
		if (isset($this->unavailableModules[$moduleId]))
		{
			return;
		}

		$this->unavailableModules[$moduleId] = true;
		(new SchemaFailureReporter())->report($moduleId, $stage, $sourceClass, $cause);
	}

	/**
	 * A module left out by a bulk consumer or skipped while the schema was restored stays out until the end
	 * of the request: the loader would count it as loaded on the next attempt.
	 */
	private function isModuleUnavailable(string $moduleId): bool
	{
		return isset($this->unavailableModules[$moduleId])
			|| in_array($moduleId, $this->controllerDataManager->getUnavailableModules(), true)
		;
	}

	/**
	 * @param list<string> $trustedRoots
	 */
	private function prepareModuleGeneratedDtos(string $moduleId, array $trustedRoots): bool
	{
		if ($trustedRoots === [])
		{
			return true;
		}

		try
		{
			$requiredDtos = $this->controllerDataManager->getRequiredGeneratedDtosByModule(
				[$moduleId => $trustedRoots],
			);
			foreach ($requiredDtos as $generatedDto)
			{
				Generator::generateByDto($generatedDto);
			}
		}
		catch (\Throwable $exception)
		{
			$this->markModuleUnavailable(
				$moduleId,
				SchemaIsolationException::STAGE_DTO_PREPARATION,
				$this->getSchemaProviderClass($moduleId),
				$exception,
			);

			return false;
		}

		return true;
	}

	/**
	 * @param MethodDescription[] $methodDescriptions
	 * @return array<string, list<string>>
	 */
	private function getTrustedDtoRootsByModule(array $methodDescriptions): array
	{
		$trustedRootsByModule = [];
		foreach ($methodDescriptions as $methodDescription)
		{
			if ($methodDescription->dtoFqcn !== null)
			{
				$trustedRootsByModule[$methodDescription->module][$methodDescription->dtoFqcn]
					= $methodDescription->dtoFqcn;
			}

			$dtoClass = $methodDescription->queryParams['dtoClass'] ?? null;
			if (is_string($dtoClass))
			{
				$trustedRootsByModule[$methodDescription->module][$dtoClass] = $dtoClass;
			}
		}

		return array_map('array_values', $trustedRootsByModule);
	}

	private function getSchemaProviderClass(string $moduleId): ?string
	{
		$moduleConfig = ServiceLocator::getInstance()->get(ModuleManager::class)->getConfigs()[$moduleId] ?? null;

		return $moduleConfig?->schemaProviderClass;
	}

	private function ensureGeneratedDtoClassesLoadedForModules(string ...$moduleIds): void
	{
		$this->controllerDataManager->ensureGeneratedDtoClassesLoaded(...$moduleIds);
	}

	private function getActionCacheKey(string $action): string
	{
		return self::METHOD_DESCRIPTIONS_CACHE_KEY . '.' . $action;
	}
}
