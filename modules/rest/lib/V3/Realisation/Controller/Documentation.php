<?php

namespace Bitrix\Rest\V3\Realisation\Controller;

use Bitrix\Main\Composite\Internals\Locker;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Main\SystemException;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\NotIdempotent;
use Bitrix\Rest\V3\Attribute\Scope;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\CacheManager;
use Bitrix\Rest\V3\Controller\RestController;
use Bitrix\Rest\V3\DefaultLanguage;
use Bitrix\Rest\V3\Documentation\DocumentationManager;
use Bitrix\Rest\V3\Dto\DynamicEnum\DynamicEnumRegistry;
use Bitrix\Rest\V3\Interaction\Response\ArrayResponse;
use Bitrix\Rest\V3\Schema\SchemaManager;

final class Documentation extends RestController
{
	private const DOCUMENTATION_CACHE_KEY = 'rest.v3.documentation.cache.key';

	#[Scope(\CRestUtil::GLOBAL_SCOPE)]
	#[Title(new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_DOCUMENTATION_DOCUMENTATION_ACTION_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'REST_V3_REALISATION_CONTROLLER_DOCUMENTATION_DOCUMENTATION_ACTION_DESCRIPTION', phraseSrcFile: __FILE__))]
	#[NotIdempotent]
	public function openApiAction(): ArrayResponse
	{
		$generation = DynamicEnumRegistry::getGeneration();
		$cacheKey = self::DOCUMENTATION_CACHE_KEY . '.' . $this->responseLanguage;

		// the lock guards generation only, a warm cache must never wait for it
		$result = $this->getCachedOpenApi($cacheKey, $generation);
		if ($result === null)
		{
			if (!Locker::lock(self::DOCUMENTATION_CACHE_KEY))
			{
				throw new SystemException('Generation in progress.');
			}

			try
			{
				$result = $this->getCachedOpenApi($cacheKey, $generation);
				if ($result === null)
				{
					$manager = new DocumentationManager($this->responseLanguage ?: DefaultLanguage::get());
					$result = $manager->generateDataForJson();
					/** @var SchemaManager $schemaManager */
					$schemaManager = ServiceLocator::getInstance()->get(SchemaManager::class);
					CacheManager::set($cacheKey, [
						'dynamicEnumGeneration' => $generation,
						'openApi' => $result,
						'rebuildAfter' => $schemaManager->getDerivedCacheRebuildAfter(),
					], CacheManager::ONE_HOUR_TTL);
				}
			}
			finally
			{
				Locker::unlock(self::DOCUMENTATION_CACHE_KEY);
			}
		}

		return (new ArrayResponse($result))->setShowDebugInfo(false)->setShowRawData(true);
	}

	/**
	 * A document built from incomplete data is a miss once its deadline has passed,
	 * a document without a deadline is complete.
	 */
	private function getCachedOpenApi(string $cacheKey, int $generation): ?array
	{
		$cached = CacheManager::get($cacheKey, CacheManager::ONE_HOUR_TTL);
		$rebuildAfter = is_array($cached) ? ($cached['rebuildAfter'] ?? null) : null;

		return is_array($cached)
			&& ($cached['dynamicEnumGeneration'] ?? null) === $generation
			&& is_array($cached['openApi'] ?? null)
			&& ($rebuildAfter === null || (is_int($rebuildAfter) && $rebuildAfter > time()))
				? $cached['openApi']
				: null;
	}
}
