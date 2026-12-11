<?php

namespace Bitrix\Rest\V3\Realisation\Controller;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Schema\MethodDescription;
use Bitrix\Rest\V3\Schema\SchemaIsolationException;
use Bitrix\Rest\V3\Schema\SchemaManager;

final class Scope extends RestController
{
	private const SCOPE_CACHE_KEY = 'rest.v3.scope.cache.key';

	#[Title(new LocalizableMessage(
		code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_LIST_ACTION_TITLE',
		phraseSrcFile: __FILE__,
	))]
	#[Description(new LocalizableMessage(
		code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_LIST_ACTION_DESCRIPTION',
		phraseSrcFile: __FILE__,
	))]
	public function listAction(?string $filterModule = null, ?string $filterController = null, ?string $filterMethod = null): ArrayResponse
	{
		$cacheKey = self::SCOPE_CACHE_KEY . '.' . $this->responseLanguage;

		$scopes = $this->readCachedScopes(CacheManager::get($cacheKey));
		if ($scopes === null)
		{
			/** @var SchemaManager $schemaManager */
			$schemaManager = ServiceLocator::getInstance()->get(SchemaManager::class);
			$methodDescriptions = $schemaManager->ensureGeneratedDtoClassesLoadedByModule(array_filter(
				$schemaManager->getMethodDescriptions(),
				static fn(MethodDescription $methodDescription): bool => $methodDescription->isEnabled && !$methodDescription->isHidden,
			));

			$scopes = [];

			$dtos = $this->createDtos($schemaManager, $methodDescriptions);

			$dtoFields = [];

			foreach ($methodDescriptions as $methodDescription)
			{
				if (!$schemaManager->tryIncludeModule($methodDescription->module))
				{
					continue;
				}
				if ($methodDescription->controllerFqcn)
				{
					if (
						$methodDescription->dtoFqcn
						&& isset($dtos[$methodDescription->dtoFqcn])
						&& !isset($dtoFields[$methodDescription->dtoFqcn])
					)
					{
						$dtoFields[$methodDescription->dtoFqcn] = [];

						foreach ($dtos[$methodDescription->dtoFqcn]->getFields()->getMetaList() as $dtoField)
						{
							$dtoFieldData = [
								'name' => $dtoField->getPropertyName(),
								'title' => $dtoField->getTitle() instanceof LocalizableMessage ? $dtoField->getTitle()->localize($this->responseLanguage) : $dtoField->getTitle(),
								'description' => $dtoField->getDescription() instanceof LocalizableMessage ? $dtoField->getDescription()->localize($this->responseLanguage) : $dtoField->getDescription(),
							];

							$dtoFields[$methodDescription->dtoFqcn][$dtoField->getPropertyName()] = $dtoFieldData;
						}
						$dtoFields[$methodDescription->dtoFqcn] = array_values($dtoFields[$methodDescription->dtoFqcn]);
					}
				}

				$scopeFields = $methodDescription->dtoFqcn && isset($dtoFields[$methodDescription->dtoFqcn]) ? $dtoFields[$methodDescription->dtoFqcn] : null;

				foreach ($methodDescription->scopes as $scope)
				{
					$parts = explode('.', $scope);
					$currentModule = $parts[0] ?? null;
					$currentController = implode('.', array_slice($parts, 1, -1)) ?: null;
					$currentMethod = end($parts) ?: null;

					if ($currentModule && $currentController && $currentMethod && !isset($scopes[$currentModule][$currentController][$currentMethod]))
					{
						// scope: module.controller.method
						$scopes[$currentModule][$currentController][$currentMethod] = [
							'scope' => $scope,
							'title' => $methodDescription->title instanceof LocalizableMessage ? $methodDescription->title->localize($this->responseLanguage) : $methodDescription->title,
							'description' => $methodDescription->description instanceof LocalizableMessage ? $methodDescription->description->localize($this->responseLanguage) : $methodDescription->description,
							'fields' => $scopeFields,
						];
					}
					elseif ($currentModule && $currentController && !isset($scopes[$currentModule][$currentController]['*']))
					{
						// scope: module.controller
						$scopes[$currentModule][$currentController]['*'] = [
							'scope' => $scope,
							'title' => (new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_ALL_CONTROLLER_METHODS_TITLE'))->localize($this->responseLanguage),
							'description' => (new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_ALL_CONTROLLER_METHODS_DESCRIPTION'))->localize($this->responseLanguage),
							'fields' => $scopeFields,
						];
					}
					elseif ($currentModule && !isset($scopes[$currentModule]['*']))
					{
						// Scope: module
						$scopes[$currentModule]['*']['*'] = [
							'scope' => $scope,
							'title' => (new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_ALL_MODULE_METHODS_TITLE'))->localize($this->responseLanguage),
							'description' => (new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_SCOPE_ALL_MODULE_METHODS_DESCRIPTION'))->localize($this->responseLanguage),
							'fields' => null,
						];
					}
				}
			}

			unset($scopes['_global']);

			CacheManager::set($cacheKey, [
				'scopes' => $scopes,
				'rebuildAfter' => $schemaManager->getDerivedCacheRebuildAfter(),
			]);
		}

		$result = $this->filterScopes($scopes, $filterModule, $filterController, $filterMethod);

		return new ArrayResponse($result);
	}

	/**
	 * Creates the DTOs of the listed methods before any scope is listed. A DTO that throws while it is created
	 * leaves its module out until the end of the request, so none of the module's scopes gets into the list.
	 *
	 * @param MethodDescription[] $methodDescriptions
	 * @return array<string, Dto>
	 */
	private function createDtos(SchemaManager $schemaManager, array $methodDescriptions): array
	{
		$dtos = [];
		foreach ($methodDescriptions as $methodDescription)
		{
			$dtoFqcn = $methodDescription->dtoFqcn;
			if (
				!$methodDescription->controllerFqcn
				|| !$dtoFqcn
				|| isset($dtos[$dtoFqcn])
				|| !$schemaManager->tryIncludeModule($methodDescription->module)
			)
			{
				continue;
			}

			try
			{
				$dtos[$dtoFqcn] = $dtoFqcn::create();
			}
			catch (\Throwable $exception)
			{
				$schemaManager->markModuleUnavailable(
					$methodDescription->module,
					SchemaIsolationException::STAGE_DTO_PREPARATION,
					$dtoFqcn,
					$exception,
				);
			}
		}

		return $dtos;
	}

	/**
	 * Returns null when the list has to be built: nothing is cached, or the list was built from incomplete data
	 * and its deadline has passed. A plain list is a value cached before the deadline was tracked and is complete.
	 */
	private function readCachedScopes(mixed $cacheData): ?array
	{
		if (!is_array($cacheData))
		{
			return null;
		}

		if (!array_key_exists('rebuildAfter', $cacheData))
		{
			return $cacheData;
		}

		$rebuildAfter = $cacheData['rebuildAfter'];
		if (
			!is_array($cacheData['scopes'] ?? null)
			|| ($rebuildAfter !== null && (!is_int($rebuildAfter) || $rebuildAfter <= time()))
		)
		{
			return null;
		}

		return $cacheData['scopes'];
	}

	private function filterScopes(array $scopes, ?string $filterModule, ?string $filterController, ?string $filterMethod): array
	{
		if ($filterModule === null && $filterController === null && $filterMethod === null)
		{
			return $scopes;
		}

		$result = [];

		foreach ($scopes as $module => $moduleData)
		{
			if ($filterModule !== null && $module !== $filterModule)
			{
				continue;
			}

			foreach ($moduleData as $controller => $controllerData)
			{
				if ($filterController !== null && $controller !== $filterController)
				{
					continue;
				}

				foreach ($controllerData as $method => $methodData)
				{
					if ($filterMethod !== null && $method !== $filterMethod)
					{
						continue;
					}

					if ($filterModule !== null)
					{
						if ($filterController !== null)
						{
							$result[$module][$controller][$method] = $methodData;
						}
						else
						{
							$result[$module][$controller][$method] = $methodData;
						}
					}
					else
					{
						$result[$module][$controller][$method] = $methodData;
					}
				}
			}
		}

		return $result;
	}
}
