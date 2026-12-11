<?php

namespace Bitrix\Rest\V3\Schema;

use Bitrix\Main\ClassLocator;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Attribute\Enabled;
use Bitrix\Rest\V3\Attribute\FieldAccess;
use Bitrix\Rest\V3\Attribute\McpTool;
use Bitrix\Rest\V3\Attribute\OrmEntity;
use Bitrix\Rest\V3\Attribute\Scope;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Documentation\Attributes\Deprecated;
use Bitrix\Rest\V3\Documentation\Attributes\Hidden;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\Generator;
use Bitrix\Rest\V3\Dto\TypeHelper;
use Bitrix\Rest\V3\Exception\TooManyAttributesException;
use Bitrix\Rest\V3\Mcp\McpToolMetadata;
use Bitrix\Rest\V3\Interaction\Response\Response;
use Bitrix\Rest\V3\Realisation\Controller\Field;
use Bitrix\Rest\V3\Realisation\Controller\Field\Custom;
use Bitrix\Rest\V3\Realisation\Dto\DtoFieldDto;
use Bitrix\Rest\V3\Realisation\Dto\Field\Custom\EnumDto;
use Bitrix\Rest\V3\Realisation\Dto\Field\CustomDto;
use ReflectionClass;
use ReflectionMethod;

final class ControllerDataManager
{
	private const CONTROLLERS_DATA_CACHE_KEY = 'rest.v3.ControllerDataManager.controllersData.cache.key';

	private const GENERATED_DTO_CACHE_KEY = 'rest.v3.ControllerDataManager.generatedDto.cache.key';

	private const GENERATED_DTO_CATALOG_CACHE_KEY = 'rest.v3.ControllerDataManager.generatedDtoCatalog.cache.key';

	private const CLEANED_FAILURES_CACHE_KEY = 'rest.v3.ControllerDataManager.cleanedFailures.cache.key';

	// kept outside the V3 cache directory, so that its cleaning does not forget the failures it was cleaned for
	private const CLEANED_FAILURES_CACHE_DIR = 'rest/v3_schema_state';

	private static array $byName;

	private static array $byModule;

	/**
	 * Time after which the loaded schema is built again; null for a schema built without failures.
	 */
	private static ?int $rebuildAfter = null;

	private array $systemControllersData = [];

	private array $reflections = [];

	private array $dtos = [];

	private ?GeneratedDtoCatalog $generatedDtoCatalog = null;

	private array $generatedDtoProviderDataByModule = [];

	private array $generatedDtosToCache = [];

	private bool $generatedDtoIndexChanged = false;

	/**
	 * Failures of the last schema build: "<moduleId>" for a skipped module,
	 * "<moduleId>:<controllerFqcn>" for a skipped controller.
	 *
	 * @var list<string>
	 */
	private array $failures = [];

	/**
	 * Modules that threw while included to restore the schema. The loader counts such a module as loaded
	 * on the next attempt, so it is left out until the end of the request.
	 *
	 * @var array<string, true>
	 */
	private array $unavailableModules = [];

	public function getData()
	{
		if (!isset(self::$byName) || !isset(self::$byModule))
		{
			$this->loadControllersData();
		}

		return [
			'byName' => self::$byName,
			'byModule' => self::$byModule,
		];
	}

	/**
	 * Returns the time after which the schema loaded by {@see getData()} is built again,
	 * or null when no module or controller failed while it was built.
	 */
	public function getRebuildAfter(): ?int
	{
		return self::$rebuildAfter;
	}

	/**
	 * Returns the modules left out until the end of the request because they threw while included
	 * to restore the schema: none of their methods may be reached.
	 *
	 * @return list<string>
	 */
	public function getUnavailableModules(): array
	{
		return array_keys($this->unavailableModules);
	}

	private function loadControllersData(): void
	{
		$items = CacheManager::get(self::CONTROLLERS_DATA_CACHE_KEY, CacheManager::SCHEMA_TTL);
		if (
			!is_array($items)
			|| $this->isCachedSchemaExpired($items)
			|| !$this->restoreControllersFromCache($items)
		)
		{
			$controllersCacheData = [];
			$controllersData = [];
			$generatedDtosByModule = [];
			$this->generatedDtoCatalog = new GeneratedDtoCatalog();
			$this->failures = [];

			$this->systemControllersData[Field::class] = new ControllerData(
				module: 'rest',
				controllerFqcn: Field::class,
				dtoFqcn: DtoFieldDto::class,
				namespace: 'Bitrix\Rest\V3\Realisation\Controller',
				enabled: true,
			);

			$this->systemControllersData[Custom::class] = new ControllerData(
				module: 'rest',
				controllerFqcn: Custom::class,
				dtoFqcn: CustomDto::class,
				namespace: 'Bitrix\Rest\V3\Realisation\Controller',
				enabled: true,
			);

			$this->systemControllersData[Custom\Enum::class] = new ControllerData(
				module: 'rest',
				controllerFqcn: Custom\Enum::class,
				dtoFqcn: EnumDto::class,
				namespace: 'Bitrix\Rest\V3\Realisation\Controller',
				enabled: true,
			);

			$modulesConfig = ServiceLocator::getInstance()->get(ModuleManager::class)->getConfigs();
			foreach ($modulesConfig as $moduleId => $moduleConfig)
			{
				$moduleData = $this->collectModuleData($moduleId, $moduleConfig);
				if ($moduleData === null)
				{
					continue;
				}

				foreach ($moduleData['controllers'] as $controllerName => $controllerData)
				{
					$this->registerControllerData(
						$controllerName,
						$controllerData,
						$controllersCacheData,
						$controllersData,
					);
				}
				$generatedDtosByModule[$moduleId] = $moduleData['generatedDtos'];
			}

			foreach ($this->systemControllersData as $systemControllerData)
			{
				$this->registerControllerData(
					$systemControllerData->controllerFqcn,
					$systemControllerData,
					$controllersCacheData,
					$controllersData,
				);
			}

			$this->failures = array_values(array_unique($this->failures));
			sort($this->failures, SORT_STRING);
			$rebuildAfter = $this->failures === [] ? null : time() + CacheManager::PARTIAL_SCHEMA_TTL;

			if ($this->failures !== $this->getCleanedFailures())
			{
				// method and controller entries and the derived caches of the previous schema must not outlive it
				CacheManager::cleanAll();
				CacheManager::setWithDir(
					self::CLEANED_FAILURES_CACHE_KEY,
					$this->failures,
					self::CLEANED_FAILURES_CACHE_DIR,
				);
			}

			$this->saveControllersData($controllersCacheData, $generatedDtosByModule, $rebuildAfter);
			$this->publishControllersData($controllersData, $rebuildAfter);
		}
	}

	/**
	 * A schema cached without failed modules or controllers is a miss once its deadline has passed.
	 */
	private function isCachedSchemaExpired(array $items): bool
	{
		$rebuildAfter = $items['rebuildAfter'] ?? null;

		return $rebuildAfter !== null && (!is_int($rebuildAfter) || $rebuildAfter <= time());
	}

	/**
	 * Returns the failures the V3 cache directory was last cleaned for. It is read just before the decision
	 * rather than taken from the schema read before the build, so that builds started on an empty cache
	 * do not clean it one after another. No value, also after an updated module has changed the signature
	 * of the cache keys, stands for a complete schema.
	 *
	 * @return list<string>
	 */
	private function getCleanedFailures(): array
	{
		$failures = CacheManager::getWithDir(self::CLEANED_FAILURES_CACHE_KEY, self::CLEANED_FAILURES_CACHE_DIR);

		return is_array($failures) ? $failures : [];
	}

	/**
	 * Returns the failures the cached schema was built with. A value cached before failures were tracked,
	 * or no value at all, stands for a complete schema.
	 *
	 * @return list<string>
	 */
	private function getCachedFailures(mixed $items): array
	{
		$failures = is_array($items) ? ($items['failures'] ?? []) : [];

		return is_array($failures) ? $failures : [];
	}

	/**
	 * Collects the controllers and generated DTOs of a module. A failed module is logged and left out:
	 * the field methods and generated DTOs it has added by then are rolled back.
	 *
	 * @return array{controllers: array<string, ControllerData>, generatedDtos: GeneratedDto[]}|null
	 */
	private function collectModuleData(string $moduleId, ModuleConfig $moduleConfig): ?array
	{
		$systemControllersData = $this->copySystemControllersData();
		$generatedDtoCatalog = clone $this->getGeneratedDtoCatalog();
		$stage = SchemaIsolationException::STAGE_MODULE;
		try
		{
			if (!Loader::includeModule($moduleId))
			{
				return null;
			}

			$stage = SchemaIsolationException::STAGE_SCHEMA_PROVIDER;
			[$generatedDtos, $customControllerData] = $this->readSchemaProvider($moduleConfig);
			$stage = SchemaIsolationException::STAGE_MODULE;

			foreach ($generatedDtos as $generatedDto)
			{
				$this->getGeneratedDtoCatalog()->registerDto($generatedDto, $moduleId);
			}

			$controllersData = $this->collectModuleControllersData($moduleId, $moduleConfig, $customControllerData);
		}
		catch (\Throwable $exception)
		{
			$this->systemControllersData = $systemControllersData;
			$this->generatedDtoCatalog = $generatedDtoCatalog;
			$this->reportFailure(
				$moduleId,
				$stage,
				$stage === SchemaIsolationException::STAGE_SCHEMA_PROVIDER ? $moduleConfig->schemaProviderClass : null,
				$exception,
			);

			return null;
		}

		return [
			'controllers' => $controllersData,
			'generatedDtos' => $generatedDtos,
		];
	}

	/**
	 * @return array{0: GeneratedDto[], 1: array<string, ControllerData>}
	 */
	private function readSchemaProvider(ModuleConfig $moduleConfig): array
	{
		$schemaProviderClass = $moduleConfig->schemaProviderClass;
		if (
			$schemaProviderClass === null
			|| !class_exists($schemaProviderClass)
			|| !is_subclass_of($schemaProviderClass, SchemaProvider::class)
		)
		{
			return [[], []];
		}

		$schemaProvider = new $schemaProviderClass();
		$generatedDtos = $this->getGeneratedDtosFromSchemaProvider($schemaProvider);
		$controllersData = [];
		foreach ($schemaProvider->getControllersData() as $controllerData)
		{
			$controllersData[$controllerData->controllerFqcn] = $controllerData;
		}

		return [$generatedDtos, $controllersData];
	}

	/**
	 * @param array<string, ControllerData> $customControllerData
	 * @return array<string, ControllerData>
	 */
	private function collectModuleControllersData(
		string $moduleId,
		ModuleConfig $moduleConfig,
		array $customControllerData,
	): array
	{
		$namespaces = array_merge(
			[$moduleConfig->defaultNamespace],
			$moduleConfig->namespaces,
		);

		$discoveredControllersData = [];
		$skippedProviderControllersData = [];
		$skippedControllerUris = [];
		foreach ($namespaces as $namespace)
		{
			$classes = ClassLocator::getClassesByNamespace($namespace);
			foreach ($classes as $controllerClass)
			{
				try
				{
					$controllerReflection = new ReflectionClass($controllerClass);
					if (!$controllerReflection->isSubclassOf(RestController::class))
					{
						continue;
					}

					$dtoClass = $this->getDtoClassFromAttributes($controllerReflection);
					$isEnabled = $this->resolveControllerEnabled($controllerReflection);
					$providerControllerData = $customControllerData[$controllerClass] ?? null;

					$controllerData = $this->createDiscoveredControllerData(
						module: $moduleId,
						controllerFqcn: $controllerClass,
						namespace: $namespace,
						dtoFqcn: $dtoClass,
						isEnabled: $isEnabled,
						providerControllerData: $providerControllerData,
					);

					$this->addMethodDescriptionsByControllerReflection($controllerData, $controllerReflection);

					if ($providerControllerData !== null)
					{
						foreach ($providerControllerData->getMethods() as $customMethodDescription)
						{
							$controllerData->addMethod($customMethodDescription);
						}
						unset($customControllerData[$controllerClass]);
					}
				}
				catch (\Throwable $exception)
				{
					// the provider description of a skipped controller must not become a controller of its own,
					// while the routes of the controller stay its own and generated field methods do not take them
					if (isset($customControllerData[$controllerClass]))
					{
						$skippedProviderControllersData[$controllerClass] = $customControllerData[$controllerClass];
						unset($customControllerData[$controllerClass]);
					}
					$skippedControllerUris[] = (new ControllerData(
						module: $moduleId,
						controllerFqcn: $controllerClass,
						namespace: $namespace,
					))->getUri();
					$this->reportFailure(
						$moduleId,
						SchemaIsolationException::STAGE_CONTROLLER,
						$controllerClass,
						$exception,
					);

					continue;
				}

				$discoveredControllersData[$controllerReflection->getName()] = $controllerData;
			}
		}

		// generated field methods must not shadow routes another controller of the module declares itself
		$declaredActionUris = $this->collectDeclaredActionUris(
			array_merge($discoveredControllersData, $customControllerData, $skippedProviderControllersData),
			$skippedControllerUris,
		);

		$controllersData = [];
		foreach ($discoveredControllersData as $controllerName => $controllerData)
		{
			$systemControllersData = $this->copySystemControllersData();
			try
			{
				$dto = $this->registerDto($controllerData->dtoFqcn);
				if ($dto !== null)
				{
					$this->addDtoFieldMethods($dto, $controllerData, $declaredActionUris);
				}
				elseif (
					$controllerData->dtoFqcn !== null
					&& $this->getGeneratedDtoCatalog()->hasDto($controllerData->dtoFqcn)
				)
				{
					$this->addDtoFieldMethodsForResourceUri(
						$controllerData->dtoFqcn,
						$controllerData->module,
						$controllerData->getUri(),
						$declaredActionUris,
					);
				}
			}
			catch (\Throwable $exception)
			{
				$this->systemControllersData = $systemControllersData;
				$this->reportFailure(
					$moduleId,
					SchemaIsolationException::STAGE_CONTROLLER,
					$controllerData->controllerFqcn,
					$exception,
				);

				continue;
			}

			$controllersData[$controllerName] = $controllerData;
		}

		foreach ($customControllerData as $controllerData)
		{
			$systemControllersData = $this->copySystemControllersData();
			try
			{
				$this->addDtoFieldMethodsForCustomController($controllerData, $declaredActionUris);
			}
			catch (\Throwable $exception)
			{
				$this->systemControllersData = $systemControllersData;
				$this->reportFailure(
					$moduleId,
					SchemaIsolationException::STAGE_CONTROLLER,
					$controllerData->controllerFqcn,
					$exception,
				);

				continue;
			}

			$controllersData[$controllerData->controllerFqcn] = $controllerData;
		}

		return $controllersData;
	}

	/**
	 * @return array<string, ControllerData>
	 */
	private function copySystemControllersData(): array
	{
		return array_map(
			static fn(ControllerData $controllerData): ControllerData => clone $controllerData,
			$this->systemControllersData,
		);
	}

	private function reportFailure(string $moduleId, string $stage, ?string $sourceClass, \Throwable $exception): void
	{
		(new SchemaFailureReporter())->report($moduleId, $stage, $sourceClass, $exception);

		$this->failures[] = $stage === SchemaIsolationException::STAGE_CONTROLLER
			? $moduleId . ':' . $sourceClass
			: $moduleId
		;
	}

	/**
	 * Writes the schema built from the modules that did not fail.
	 *
	 * @param array<string, array> $controllersCacheData
	 * @param array<string, GeneratedDto[]> $generatedDtosByModule
	 */
	private function saveControllersData(
		array $controllersCacheData,
		array $generatedDtosByModule,
		?int $rebuildAfter,
	): void
	{
		foreach ($generatedDtosByModule as $moduleId => $generatedDtos)
		{
			foreach ($generatedDtos as $generatedDto)
			{
				$this->saveGeneratedDtoByFqcn($generatedDto);
			}
			$this->saveGeneratedDtosByModuleId($moduleId, $generatedDtos);
		}

		foreach ($controllersCacheData as $controllerName => $controllerCacheData)
		{
			CacheManager::set(
				$this->getControllerCacheKey($controllerName),
				$controllerCacheData,
				CacheManager::SCHEMA_TTL,
			);
		}

		$generatedDtoCatalog = $this->getGeneratedDtoCatalog();
		CacheManager::set(
			self::CONTROLLERS_DATA_CACHE_KEY,
			[
				'controllers' => $controllersCacheData,
				'generatedDtoCatalog' => $generatedDtoCatalog->getCacheData(),
				'failures' => $this->failures,
				'rebuildAfter' => $rebuildAfter,
			],
			CacheManager::SCHEMA_TTL,
		);
		$this->saveGeneratedDtoCatalog($generatedDtoCatalog);
	}

	/**
	 * A cache that loads no controller, for example after the modules of its controllers were removed,
	 * is treated as missing.
	 */
	private function restoreControllersFromCache(array $items): bool
	{
		$this->failures = $this->getCachedFailures($items);
		$rebuildAfter = is_int($items['rebuildAfter'] ?? null) ? $items['rebuildAfter'] : null;

		$controllersCacheData = $items['controllers'] ?? $items;
		$this->generatedDtoCatalog = $this->restoreGeneratedDtoCatalogFromCacheData($items);
		$controllersData = [];
		$includedModules = [];
		foreach ($controllersCacheData as $controllerCacheData)
		{
			$moduleId = $controllerCacheData['module'];
			$includedModules[$moduleId] ??= $this->includeRestoredModule($moduleId, $rebuildAfter);
			if (!$includedModules[$moduleId])
			{
				continue;
			}

			$controllerData = ControllerData::fromArray($controllerCacheData);
			$controllersData[$controllerData->controllerFqcn] = $controllerData;
		}

		if ($controllersData === [])
		{
			return false;
		}

		if ($this->unavailableModules !== [])
		{
			// the field methods of a module are kept by the system controllers of rest
			$controllersData = array_map($this->withoutMethodsOfUnavailableModules(...), $controllersData);
		}

		$this->publishControllersData($controllersData, $rebuildAfter);

		return true;
	}

	/**
	 * A module that fails to be included is logged, and its controllers are skipped in this request only:
	 * the cached schema is kept. The module is not included again until the end of the request.
	 */
	private function includeRestoredModule(string $moduleId, ?int &$rebuildAfter): bool
	{
		if (!isset($this->unavailableModules[$moduleId]))
		{
			try
			{
				return Loader::includeModule($moduleId);
			}
			catch (\Throwable $exception)
			{
				$this->unavailableModules[$moduleId] = true;
				$this->reportFailure($moduleId, SchemaIsolationException::STAGE_MODULE, null, $exception);
			}
		}

		// whatever is built from the schema loaded in this request must not outlive the skipped module
		$skippedModuleRebuildAfter = time() + CacheManager::PARTIAL_SCHEMA_TTL;
		$rebuildAfter = min($rebuildAfter ?? $skippedModuleRebuildAfter, $skippedModuleRebuildAfter);

		return false;
	}

	private function withoutMethodsOfUnavailableModules(ControllerData $controllerData): ControllerData
	{
		$methods = array_filter(
			$controllerData->getMethods(),
			fn(MethodDescription $method): bool => !isset($this->unavailableModules[$method->module]),
		);
		if (count($methods) === count($controllerData->getMethods()))
		{
			return $controllerData;
		}

		return new ControllerData(
			module: $controllerData->module,
			controllerFqcn: $controllerData->controllerFqcn,
			dtoFqcn: $controllerData->dtoFqcn,
			namespace: $controllerData->namespace,
			enabled: $controllerData->enabled,
			methods: $methods,
		);
	}

	/**
	 * A schema provider may describe a controller that is also discovered by the namespace scan.
	 * Its dto wins over the #[DtoType] attribute, while disabling is a veto on both sides.
	 */
	private function createDiscoveredControllerData(
		string $module,
		string $controllerFqcn,
		?string $namespace,
		?string $dtoFqcn,
		bool $isEnabled,
		?ControllerData $providerControllerData,
	): ControllerData
	{
		return new ControllerData(
			module: $module,
			controllerFqcn: $controllerFqcn,
			dtoFqcn: $providerControllerData?->dtoFqcn ?? $dtoFqcn,
			namespace: $namespace,
			enabled: $isEnabled && ($providerControllerData?->enabled ?? true),
		);
	}

	/**
	 * A discovered controller skipped before its actions were read declares "<its uri>.*", every route below
	 * its uri: its actions and the field methods of its dto are not known, and no other controller takes them.
	 *
	 * @param array<string, ControllerData> $controllersData
	 * @param string[] $skippedControllerUris
	 * @return array<string, true>
	 */
	private function collectDeclaredActionUris(array $controllersData, array $skippedControllerUris = []): array
	{
		$actionUris = [];
		foreach ($controllersData as $controllerData)
		{
			foreach ($controllerData->getMethods() as $methodDescription)
			{
				$actionUris[$methodDescription->actionUri] = true;
			}
		}

		foreach ($skippedControllerUris as $controllerUri)
		{
			$actionUris[$controllerUri . '.*'] = true;
		}

		return $actionUris;
	}

	/**
	 * @param array<string, true> $declaredActionUris
	 */
	private function isActionUriDeclared(string $actionUri, array $declaredActionUris): bool
	{
		if (isset($declaredActionUris[$actionUri]))
		{
			return true;
		}

		$parentUri = '';
		foreach (array_slice(explode('.', $actionUri), 0, -1) as $segment)
		{
			$parentUri .= $segment . '.';
			if (isset($declaredActionUris[$parentUri . '*']))
			{
				return true;
			}
		}

		return false;
	}

	private function registerControllerData(
		string $controllerName,
		ControllerData $controllerData,
		array &$controllersCacheData,
		array &$controllersData,
	): void
	{
		$controllersCacheData[$controllerName] = $controllerData->toArray();
		$controllersData[$controllerName] = $controllerData;
	}

	/**
	 * Loaded data is taken for the whole schema, so a load that fails midway must not leave a part of it.
	 * The rebuild time belongs to the loaded data and is published with it.
	 *
	 * @param array<string, ControllerData> $controllersData
	 */
	private function publishControllersData(array $controllersData, ?int $rebuildAfter): void
	{
		$byModule = [];
		foreach ($controllersData as $controllerName => $controllerData)
		{
			$byModule[$controllerData->module][$controllerName] = $controllerData;
		}

		self::$byName = $controllersData;
		self::$byModule = $byModule;
		self::$rebuildAfter = $rebuildAfter;
	}

	private function getDtoClassFromAttributes(ReflectionClass $controllerReflection): ?string
	{
		$dtoTypeAttributes = $controllerReflection->getAttributes(DtoType::class);
		if (count($dtoTypeAttributes) > 1)
		{
			throw new TooManyAttributesException($controllerReflection->getName(), DtoType::class, 1);
		}

		foreach ($dtoTypeAttributes as $attribute)
		{
			/** @var DtoType $instance */
			$instance = $attribute->newInstance();
			if (!isset($this->reflections[$instance->type]))
			{
				$dtoReflection = new ReflectionClass($instance->type);
				if (!$dtoReflection->isSubclassOf(Dto::class))
				{
					return null;
				}
				$this->reflections[$instance->type] = $dtoReflection;
			}

			return $instance->type;
		}

		return null;
	}

	private function getScopesFromActionUri(string $actionUri): array
	{
		$scopeParts = explode('.', $actionUri);
		$scopeString = $scopeParts[0];
		$scopes = [$scopeString];
		$scopesCount = count($scopeParts);
		for ($i = 1; $i < $scopesCount; $i++)
		{
			if (!isset($scopeParts[$i]))
			{
				break;
			}
			$scopeString .= '.' . $scopeParts[$i];
			$scopes[] = $scopeString;
		}

		return $scopes;
	}

	private function resolveControllerEnabled(ReflectionClass $controllerReflection): bool
	{
		$enabledAttributes = $controllerReflection->getAttributes(Enabled::class);
		if ($enabledAttributes === [])
		{
			return true;
		}

		$enabledAttribute = $enabledAttributes[0]->newInstance();

		return $enabledAttribute->isEnabled();
	}

	private function getControllerCacheKey(string $controllerName): string
	{
		return self::CONTROLLERS_DATA_CACHE_KEY . '.' . $controllerName;
	}

	private function saveGeneratedDtosByModuleId(string $moduleId, array $generatedDtoCacheData): void
	{
		CacheManager::set(self::GENERATED_DTO_CACHE_KEY . '.' . $moduleId, $generatedDtoCacheData, CacheManager::SCHEMA_TTL);
	}

	/**
	 * @param array<string, mixed> $cacheData
	 */
	private function restoreGeneratedDtoCatalogFromCacheData(array $cacheData): GeneratedDtoCatalog
	{
		$catalog = $cacheData['generatedDtoCatalog'] ?? null;
		if (is_array($catalog))
		{
			return GeneratedDtoCatalog::fromCacheData($catalog);
		}

		if ($catalog instanceof GeneratedDtoCatalog)
		{
			$this->saveGeneratedDtosByFqcn($catalog);
			$catalog = GeneratedDtoCatalog::fromCacheData($catalog->getCacheData());
			$controllersCacheData = $cacheData['controllers'] ?? $cacheData;
			CacheManager::set(
				self::CONTROLLERS_DATA_CACHE_KEY,
				[
					'controllers' => $controllersCacheData,
					'generatedDtoCatalog' => $catalog->getCacheData(),
				],
				CacheManager::SCHEMA_TTL,
			);
			$this->saveGeneratedDtoCatalog($catalog);

			return $catalog;
		}

		$controllersCacheData = $cacheData['controllers'] ?? $cacheData;
		$catalog = $this->createGeneratedDtoCatalogFromCachedControllersData($controllersCacheData);
		CacheManager::set(
			self::CONTROLLERS_DATA_CACHE_KEY,
			[
				'controllers' => $controllersCacheData,
				'generatedDtoCatalog' => $catalog->getCacheData(),
			],
			CacheManager::SCHEMA_TTL,
		);
		$this->saveGeneratedDtoCatalog($catalog);

		return $catalog;
	}

	/**
	 * @param array<string, array{module: string}> $controllersCacheData
	 */
	private function createGeneratedDtoCatalogFromCachedControllersData(array $controllersCacheData): GeneratedDtoCatalog
	{
		$catalog = new GeneratedDtoCatalog();
		$moduleIds = [];
		foreach ($controllersCacheData as $controllerCacheData)
		{
			$moduleId = $controllerCacheData['module'] ?? null;
			if (is_string($moduleId) && $moduleId !== '')
			{
				$moduleIds[$moduleId] = $moduleId;
			}
		}

		foreach ($moduleIds as $moduleId)
		{
			foreach ($this->getGeneratedDtosByModuleId($moduleId) as $generatedDto)
			{
				if (!$generatedDto instanceof GeneratedDto)
				{
					throw new \InvalidArgumentException('Generated DTO cache must contain GeneratedDto instances.');
				}

				$catalog->registerDto($generatedDto, $moduleId);
				$this->saveGeneratedDtoByFqcn($generatedDto);
			}
		}

		return $catalog;
	}

	public function getGeneratedDtoCatalog(): GeneratedDtoCatalog
	{
		if ($this->generatedDtoCatalog === null)
		{
			$cachedCatalog = CacheManager::get(self::GENERATED_DTO_CATALOG_CACHE_KEY, CacheManager::SCHEMA_TTL);
			if (is_array($cachedCatalog))
			{
				$this->generatedDtoCatalog = GeneratedDtoCatalog::fromCacheData($cachedCatalog);
			}
			elseif ($cachedCatalog instanceof GeneratedDtoCatalog)
			{
				$this->saveGeneratedDtosByFqcn($cachedCatalog);
				$this->generatedDtoCatalog = GeneratedDtoCatalog::fromCacheData($cachedCatalog->getCacheData());
				$this->saveGeneratedDtoCatalog($this->generatedDtoCatalog);
			}
			else
			{
				$cacheData = CacheManager::get(self::CONTROLLERS_DATA_CACHE_KEY, CacheManager::SCHEMA_TTL);
				if (is_array($cacheData))
				{
					$this->generatedDtoCatalog = $this->restoreGeneratedDtoCatalogFromCacheData($cacheData);
					// the catalog entry can expire before the controllers data, restore it so they are not read again
					$this->saveGeneratedDtoCatalog($this->generatedDtoCatalog);
				}
				else
				{
					// an empty catalog would leave the generated DTO classes of the requested methods undeclared
					$this->loadControllersData();
				}
			}
		}

		return $this->generatedDtoCatalog;
	}

	private function saveGeneratedDtoCatalog(GeneratedDtoCatalog $catalog): void
	{
		CacheManager::set(
			self::GENERATED_DTO_CATALOG_CACHE_KEY,
			$catalog->getCacheData(),
			CacheManager::SCHEMA_TTL,
		);
	}

	/**
	 * @param array<string, list<string>> $trustedRootsByModule
	 * @return GeneratedDto[]
	 */
	public function getRequiredGeneratedDtosByModule(array $trustedRootsByModule): array
	{
		if ($trustedRootsByModule === [])
		{
			return [];
		}

		$catalog = $this->getGeneratedDtoCatalogForRecovery();
		$this->generatedDtoProviderDataByModule = [];
		$this->generatedDtosToCache = [];
		$requiredDtos = [];
		foreach ($trustedRootsByModule as $moduleId => $trustedRoots)
		{
			$dtos = $catalog->getClosureByResolver(
				fn(string $fqcn): ?GeneratedDto => $this->getGeneratedDtoByFqcn($fqcn, $moduleId),
				...$trustedRoots,
			);
			foreach ($dtos as $dto)
			{
				$requiredDtos[$dto->getFQCN()] = $dto;
			}
		}

		foreach ($this->generatedDtosToCache as $dto)
		{
			if (!$this->saveGeneratedDtoByFqcn($dto))
			{
				throw new \RuntimeException(sprintf('Could not cache generated DTO descriptor for "%s".', $dto->getFQCN()));
			}
		}
		if ($this->generatedDtoIndexChanged)
		{
			if (!CacheManager::set(
				self::GENERATED_DTO_CATALOG_CACHE_KEY,
				$catalog->getIndexCacheData(),
				CacheManager::SCHEMA_TTL,
			))
			{
				throw new \RuntimeException('Could not cache the generated DTO dependency index.');
			}
			$this->generatedDtoIndexChanged = false;
		}

		return array_values($requiredDtos);
	}

	private function getGeneratedDtoCatalogForRecovery(): GeneratedDtoCatalog
	{
		if ($this->generatedDtoCatalog === null)
		{
			$cachedCatalog = CacheManager::get(self::GENERATED_DTO_CATALOG_CACHE_KEY, CacheManager::SCHEMA_TTL);
			$isRestoredFromControllersData = false;
			if (!is_array($cachedCatalog) && !$cachedCatalog instanceof GeneratedDtoCatalog)
			{
				$controllersCacheData = CacheManager::get(self::CONTROLLERS_DATA_CACHE_KEY, CacheManager::SCHEMA_TTL);
				$cachedCatalog = is_array($controllersCacheData)
					? ($controllersCacheData['generatedDtoCatalog'] ?? null)
					: null;
				$isRestoredFromControllersData = is_array($cachedCatalog);
			}

			$this->generatedDtoCatalog = match (true)
			{
				$cachedCatalog instanceof GeneratedDtoCatalog => $cachedCatalog,
				is_array($cachedCatalog) => GeneratedDtoCatalog::fromCacheData($cachedCatalog),
				default => new GeneratedDtoCatalog(),
			};
			if ($isRestoredFromControllersData)
			{
				// the catalog entry can expire before the controllers data, restore it so they are not read again
				$this->saveGeneratedDtoCatalog($this->generatedDtoCatalog);
			}
		}

		return $this->generatedDtoCatalog;
	}

	private function getGeneratedDtoByFqcn(string $fqcn, string $moduleId): ?GeneratedDto
	{
		$catalog = $this->getGeneratedDtoCatalogForRecovery();
		$cachedDto = CacheManager::get($this->getGeneratedDtoCacheKey($fqcn), CacheManager::SCHEMA_TTL);
		$dto = $this->registerGeneratedDtoForRecovery($cachedDto, $fqcn, $moduleId, false);
		if ($dto !== null)
		{
			return $dto;
		}

		try
		{
			$cachedDto = $catalog->getDto($fqcn);
		}
		catch (\Throwable)
		{
			$cachedDto = null;
		}
		$dto = $this->registerGeneratedDtoForRecovery($cachedDto, $fqcn, $moduleId);
		if ($dto !== null)
		{
			return $dto;
		}

		if (
			$catalog->getDependenciesByFqcn($fqcn) === null
			&& (
				$this->isAvailableStaticType($fqcn)
				|| (Loader::includeModule($moduleId) && $this->isAvailableStaticType($fqcn))
			)
		)
		{
			return null;
		}

		$moduleCacheData = CacheManager::get(
			self::GENERATED_DTO_CACHE_KEY . '.' . $moduleId,
			CacheManager::SCHEMA_TTL,
		);
		$dto = $this->findGeneratedDtoForRecovery($moduleCacheData, $fqcn, $moduleId);
		if ($dto !== null)
		{
			return $dto;
		}

		if (!array_key_exists($moduleId, $this->generatedDtoProviderDataByModule))
		{
			$this->generatedDtoProviderDataByModule[$moduleId] = $this->getGeneratedDtoSourceData($moduleId);
		}
		$dto = $this->findGeneratedDtoForRecovery(
			$this->generatedDtoProviderDataByModule[$moduleId],
			$fqcn,
			$moduleId,
		);
		if ($dto === null)
		{
			throw new \RuntimeException(sprintf(
				'Generated DTO descriptor for "%s" could not be restored from module "%s".',
				$fqcn,
				$moduleId,
			));
		}

		return $dto;
	}

	private function registerGeneratedDtoForRecovery(
		mixed $candidate,
		string $fqcn,
		string $moduleId,
		bool $cacheDescriptor = true,
	): ?GeneratedDto
	{
		try
		{
			if (!$candidate instanceof GeneratedDto || $candidate->getFQCN() !== $fqcn)
			{
				return null;
			}

			$catalog = $this->getGeneratedDtoCatalogForRecovery();
			$indexChanged = $catalog->getDependenciesByFqcn($fqcn) === null
				|| $catalog->getModuleId($fqcn) !== $moduleId
			;
			$catalog->registerResolvedDto($candidate, $moduleId);
			$this->generatedDtoIndexChanged = $this->generatedDtoIndexChanged || $indexChanged;
			if ($cacheDescriptor)
			{
				$this->generatedDtosToCache[$fqcn] = $candidate;
			}

			return $candidate;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	private function findGeneratedDtoForRecovery(mixed $candidates, string $fqcn, string $moduleId): ?GeneratedDto
	{
		if (is_array($candidates))
		{
			foreach ($candidates as $candidate)
			{
				$dto = $this->registerGeneratedDtoForRecovery($candidate, $fqcn, $moduleId);
				if ($dto !== null)
				{
					return $dto;
				}
			}
		}

		return null;
	}

	private function getGeneratedDtoSourceData(string $moduleId): array
	{
		if (Loader::includeModule($moduleId))
		{
			$moduleConfig = ServiceLocator::getInstance()->get(ModuleManager::class)->getConfigs()[$moduleId] ?? null;
			$schemaProviderClass = $moduleConfig?->schemaProviderClass;
			if (
				$schemaProviderClass !== null
				&& class_exists($schemaProviderClass)
				&& is_subclass_of($schemaProviderClass, SchemaProvider::class)
			)
			{
				return (new $schemaProviderClass())->getDataForDtoGeneration();
			}
		}

		return [];
	}

	private function isAvailableStaticType(string $type): bool
	{
		if (in_array(strtolower($type), [
			'array', 'bool', 'callable', 'false', 'float', 'int', 'iterable', 'mixed', 'never',
			'null', 'object', 'parent', 'self', 'static', 'string', 'true', 'void',
		], true))
		{
			return true;
		}
		if (!class_exists($type, false))
		{
			return TypeHelper::classExists($type);
		}

		$reflection = new ReflectionClass($type);

		return !$reflection->isSubclassOf(Dto::class)
			|| !str_contains((string)$reflection->getFileName(), " : eval()'d code")
		;
	}

	private function saveGeneratedDtoByFqcn(GeneratedDto $generatedDto): bool
	{
		return CacheManager::set(
			$this->getGeneratedDtoCacheKey($generatedDto->getFQCN()),
			$generatedDto,
			CacheManager::SCHEMA_TTL,
		);
	}

	private function saveGeneratedDtosByFqcn(GeneratedDtoCatalog $catalog): void
	{
		foreach ($catalog->getClosure(...array_keys($catalog->getCacheData()['dependencies'])) as $generatedDto)
		{
			$this->saveGeneratedDtoByFqcn($generatedDto);
		}
	}

	private function getGeneratedDtoCacheKey(string $fqcn): string
	{
		return self::GENERATED_DTO_CACHE_KEY . '.fqcn.' . $fqcn;
	}

	/**
	 * A DTO that throws while it is created fails the controller it describes, as any other error of the controller.
	 */
	private function getDtoByClass(?string $dtoClass): ?Dto
	{
		if ($dtoClass === null)
		{
			return null;
		}

		if (!isset($this->dtos[$dtoClass]))
		{
			$this->dtos[$dtoClass] = $dtoClass::create();
		}

		return $this->dtos[$dtoClass];
	}

	private function registerDto(?string $dtoClass): ?Dto
	{
		if ($dtoClass === null || $this->getGeneratedDtoCatalog()->hasDto($dtoClass))
		{
			return null;
		}

		return $this->getDtoByClass($dtoClass);
	}

	/**
	 * @param array<string, true> $declaredActionUris
	 */
	private function addDtoFieldMethods(Dto $dto, ControllerData $controllerData, array $declaredActionUris): void
	{
		$this->addDtoFieldMethodsForResourceUri(
			$dto::class,
			$controllerData->module,
			$controllerData->getUri(),
			$declaredActionUris,
			$dto,
		);
	}

	/**
	 * @param array<string, true> $declaredActionUris
	 */
	private function addDtoFieldMethodsForCustomController(ControllerData $controllerData, array $declaredActionUris): void
	{
		/** @var array<string, Dto|string> $dtoByResourceUri */
		$dtoByResourceUri = [];
		foreach ($controllerData->getMethods() as $methodDescription)
		{
			$resourceUri = $this->getResourceUriByCrudMethod($methodDescription);
			if ($resourceUri === null || isset($dtoByResourceUri[$resourceUri]))
			{
				continue;
			}

			$dtoClass = $methodDescription->dtoFqcn ?? $controllerData->dtoFqcn;
			if ($dtoClass === null)
			{
				continue;
			}

			$dtoByResourceUri[$resourceUri] = $this->registerDto($dtoClass) ?? $dtoClass;
		}

		foreach ($dtoByResourceUri as $resourceUri => $dtoOrClass)
		{
			$dto = $dtoOrClass instanceof Dto ? $dtoOrClass : null;
			$dtoClass = $dto !== null ? $dto::class : $dtoOrClass;
			$this->addDtoFieldMethodsForResourceUri(
				$dtoClass,
				$controllerData->module,
				$resourceUri,
				$declaredActionUris,
				$dto,
				true,
			);
		}
	}

	private function getResourceUriByCrudMethod(MethodDescription $methodDescription): ?string
	{
		if (
			!in_array($methodDescription->method, ['add', 'delete', 'get', 'list', 'update'], true)
			|| str_contains($methodDescription->actionUri, '.field.')
		)
		{
			return null;
		}

		$methodSuffix = '.' . $methodDescription->method;
		if (!str_ends_with($methodDescription->actionUri, $methodSuffix))
		{
			return null;
		}

		$resourceUri = substr($methodDescription->actionUri, 0, -strlen($methodSuffix));

		return $resourceUri === '' ? null : $resourceUri;
	}

	/**
	 * A generated DTO has no instance here and is not judged; a DTO with user fields may get them later.
	 */
	private function isDtoWithoutFields(?Dto $dto): bool
	{
		return $dto !== null && count($dto->getFields()) === 0 && !$dto->issetUserFields();
	}

	/**
	 * @param array<string, true> $declaredActionUris
	 */
	private function addDtoFieldMethodsForResourceUri(
		string $dtoClass,
		string $module,
		string $resourceUri,
		array $declaredActionUris,
		?Dto $dto = null,
		bool $customFieldRoutesRequireAccessProvider = false,
	): void
	{
		if ($this->isDtoWithoutFields($dto))
		{
			return;
		}

		/** @var FieldAccess|null $fieldAccessAttribute */
		$fieldAccessAttribute = $dto?->getAttributeByName(FieldAccess::class);
		$accessProvider = $fieldAccessAttribute?->provider;

		$listMethodUri = $resourceUri . '.field.list';

		if (!$this->isActionUriDeclared($listMethodUri, $declaredActionUris))
		{
			$listMethodDescription = new MethodDescription(
				module: $module,
				controllerFqcn: Field::class,
				method: 'list',
				dtoFqcn: DtoFieldDto::class,
				scopes: $this->getScopesFromActionUri($listMethodUri),
				actionUri: $listMethodUri,
				title: null,
				description: null,
				queryParams: [
					'dtoClass' => $dtoClass,
				],
				accessProvider: $accessProvider,
				resourceDtoFqcn: $dtoClass,
			);

			$this->systemControllersData[Field::class]->addMethod($listMethodDescription);
		}

		$getMethodUri = $resourceUri . '.field.get';

		if (!$this->isActionUriDeclared($getMethodUri, $declaredActionUris))
		{
			$getMethodDescription = new MethodDescription(
				module: $module,
				controllerFqcn: Field::class,
				method: 'get',
				dtoFqcn: DtoFieldDto::class,
				scopes: $this->getScopesFromActionUri($getMethodUri),
				actionUri: $getMethodUri,
				title: null,
				description: null,
				queryParams: [
					'dtoClass' => $dtoClass,
				],
				accessProvider: $accessProvider,
				resourceDtoFqcn: $dtoClass,
			);

			$this->systemControllersData[Field::class]->addMethod($getMethodDescription);
		}

		if (
			$dto !== null
			&& $dto->issetUserFields()
			&& ($accessProvider !== null || !$customFieldRoutesRequireAccessProvider)
		)
		{
			$entityId = $dto->getAttributeByName(OrmEntity::class)->getUserFieldId();
			$customMethods = ['list', 'get', 'delete', 'update', 'add'];
			foreach ($customMethods as $customMethod)
			{
				$fieldsMethod = in_array($customMethod, ['add', 'update'], true);
				$customMethodUri = $resourceUri . '.field.custom.' . $customMethod;
				if (!$this->isActionUriDeclared($customMethodUri, $declaredActionUris))
				{
					$customMethodDescription = new MethodDescription(
						module: $module,
						controllerFqcn: Custom::class,
						method: $customMethod,
						dtoFqcn: CustomDto::class,
						scopes: $this->getScopesFromActionUri($customMethodUri),
						actionUri: $customMethodUri,
						title: null,
						description: null,
						queryParams: $fieldsMethod ? ['fields' => ['entityId' => $entityId]] : ['entityId' => $entityId],
						accessProvider: $accessProvider,
						resourceDtoFqcn: $dto::class,
					);
					$this->systemControllersData[Custom::class]->addMethod($customMethodDescription);
				}

				$enumMethodUri = $resourceUri . '.field.custom.enum.' . $customMethod;
				if (!$this->isActionUriDeclared($enumMethodUri, $declaredActionUris))
				{
					$customEnumMethodDescription = new MethodDescription(
						module: $module,
						controllerFqcn: Custom\Enum::class,
						method: $customMethod,
						dtoFqcn: EnumDto::class,
						scopes: $this->getScopesFromActionUri($enumMethodUri),
						actionUri: $enumMethodUri,
						title: null,
						description: null,
						queryParams: $fieldsMethod ? ['fields' => ['entityId' => $entityId]] : ['entityId' => $entityId],
						accessProvider: $accessProvider,
						resourceDtoFqcn: $dto::class,
					);
					$this->systemControllersData[Custom\Enum::class]->addMethod($customEnumMethodDescription);
				}
			}
		}
	}

	public function getByName(string $name)
	{
		$controllerCacheKey = $this->getControllerCacheKey($name);
		$controllerCacheData = CacheManager::get($controllerCacheKey, CacheManager::SCHEMA_TTL);
		if ($controllerCacheData === null)
		{
			$controllersData = $this->getData();
			$controllerData = $controllersData['byName'][$name] ?? null;
			if ($controllerData !== null)
			{
				// the entry can expire before the full controllers data, restore it so the next lookup skips them
				CacheManager::set($controllerCacheKey, $controllerData->toArray(), CacheManager::SCHEMA_TTL);
			}
		}
		else
		{
			$controllerData = ControllerData::fromArray($controllerCacheData);
		}

		return $controllerData;
	}

	/**
	 * @param string $moduleId
	 * @return GeneratedDto[]
	 */
	public function getGeneratedDtosByModuleId(string $moduleId): array
	{
		$dtos = CacheManager::get(self::GENERATED_DTO_CACHE_KEY . '.' . $moduleId, CacheManager::SCHEMA_TTL);
		if ($dtos === null && Loader::includeModule($moduleId))
		{
			$moduleConfig = ServiceLocator::getInstance()->get(ModuleManager::class)->getConfigs()[$moduleId] ?? null;
			$schemaProviderClass = $moduleConfig?->schemaProviderClass;
			$dtos = [];

			try
			{
				if (
					$schemaProviderClass !== null
					&& class_exists($schemaProviderClass)
					&& is_subclass_of($schemaProviderClass, SchemaProvider::class)
				)
				{
					$dtos = $this->getGeneratedDtosFromSchemaProvider(new $schemaProviderClass());
				}
			}
			catch (\Throwable $exception)
			{
				// the empty list is not cached, so the provider is asked again once it is fixed
				$this->reportFailure(
					$moduleId,
					SchemaIsolationException::STAGE_SCHEMA_PROVIDER,
					$schemaProviderClass,
					$exception,
				);

				return [];
			}

			$this->saveGeneratedDtosByModuleId($moduleId, $dtos);
		}

		return $dtos !== null ? $dtos : [];
	}

	/**
	 * @return GeneratedDto[]
	 */
	private function getGeneratedDtosFromSchemaProvider(SchemaProvider $schemaProvider): array
	{
		$dtos = [];
		foreach ($schemaProvider->getDataForDtoGeneration() as $generatedDto)
		{
			if (!$generatedDto instanceof GeneratedDto)
			{
				throw new \InvalidArgumentException('SchemaProvider::getDataForDtoGeneration must return array of GeneratedDto instances.');
			}

			$dtos[] = $generatedDto;
		}

		return $dtos;
	}

	/**
	 * Restores eval-generated DTO classes from cached descriptors for the given modules.
	 * Warm schema/documentation reads keep only FQCN; PHP classes must be rebuilt per request.
	 */
	public function ensureGeneratedDtoClassesLoaded(string ...$moduleIds): void
	{
		foreach (array_unique($moduleIds) as $moduleId)
		{
			if ($moduleId === '')
			{
				continue;
			}

			foreach ($this->getGeneratedDtosByModuleId($moduleId) as $generatedDto)
			{
				if (!$generatedDto instanceof GeneratedDto)
				{
					throw new \InvalidArgumentException('Generated DTO cache must contain GeneratedDto instances.');
				}

				Generator::generateByDto($generatedDto);
			}
		}
	}

	private function addMethodDescriptionsByControllerReflection(ControllerData $controllerData, ReflectionClass $controllerReflection): void
	{
		foreach ($controllerReflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method)
		{
			if (!str_ends_with($method->name, 'Action'))
			{
				continue;
			}

			$methodName = str_replace('Action', '', $method->name);
			$returnType = $method->getReturnType()?->getName();

			if (!TypeHelper::isSubclassOf($returnType, Response::class))
			{
				continue;
			}

			$actionUri = $controllerData->getMethodUri($methodName);
			$scopes = $this->getScopesFromActionUri($actionUri);

			$methodDescriptionData = [
				'module' => $controllerData->module,
				'method' => $methodName,
				'controllerFqcn' => $controllerData->controllerFqcn,
				'dtoFqcn' => $controllerData->dtoFqcn,
				'scopes' => $scopes,
				'actionUri' => $actionUri,
				'title' => null,
				'description' => null,
				'isEnabled' => true,
				'queryParams' => null,
				'isHidden' => false,
				'mcpTool' => null,
			];
			$isHidden = false;
			$isDeprecated = false;

			foreach ($method->getAttributes() as $attribute)
			{
				$attributeName = $attribute->getName();
				$attributeInstance = $attribute->newInstance();

				match ($attributeName)
				{
					Scope::class => $methodDescriptionData['scopes'][] = $attributeInstance->value,
					Title::class => $methodDescriptionData['title'] = $attributeInstance->value,
					Description::class => $methodDescriptionData['description'] = $attributeInstance->value,
					McpTool::class => $methodDescriptionData['mcpTool'] = McpToolMetadata::fromAttribute($attributeInstance),
					Hidden::class => $isHidden = $methodDescriptionData['isHidden'] = true,
					Deprecated::class => $isDeprecated = true,
					Enabled::class => $methodDescriptionData['isEnabled'] = $attributeInstance->isEnabled(),
					default => null,
				};
			}

			if ($isHidden || $isDeprecated || !$methodDescriptionData['isEnabled'])
			{
				$methodDescriptionData['mcpTool'] = null;
			}

			$methodDescription = new MethodDescription(
				module: $methodDescriptionData['module'],
				controllerFqcn: $methodDescriptionData['controllerFqcn'],
				method: $methodDescriptionData['method'],
				dtoFqcn: $methodDescriptionData['dtoFqcn'],
				scopes: array_unique($methodDescriptionData['scopes']),
				actionUri: $methodDescriptionData['actionUri'],
				title: $methodDescriptionData['title'],
				description: $methodDescriptionData['description'],
				isEnabled: $methodDescriptionData['isEnabled'],
				queryParams: $methodDescriptionData['queryParams'],
				isHidden: $methodDescriptionData['isHidden'],
				mcpTool: $methodDescriptionData['mcpTool'],
				isDeprecated: $isDeprecated,
			);

			$controllerData->addMethod($methodDescription);
		}
	}
}
