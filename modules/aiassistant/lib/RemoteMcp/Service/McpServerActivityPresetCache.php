<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Service;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\DI\ServiceLocator;

class McpServerActivityPresetCache
{
	private const CACHE_KEY = 'remote_mcp_activity_presets';
	private const CACHE_TTL = 600;
	private const CACHE_DIR = '/aiassistant/remote_mcp/activity_presets';
	private const CACHE_TAG = 'aiassistant_remote_mcp_activity_presets';

	private Cache $cache;
	private TaggedCache $taggedCache;
	private McpServerFeatureFilter $featureFilter;

	public function __construct(
		?Cache $cache = null,
		?McpServerFeatureFilter $featureFilter = null,
		?TaggedCache $taggedCache = null,
	)
	{
		$this->cache = $cache ?? Cache::createInstance();
		$this->featureFilter = $featureFilter ?? new McpServerFeatureFilter();
		$this->taggedCache = $taggedCache ?? ServiceLocator::getInstance()->get(TaggedCache::class);
	}

	public function get(callable $loader): array
	{
		$cacheId = $this->getCacheId();
		if ($this->cache->initCache(self::CACHE_TTL, $cacheId, self::CACHE_DIR))
		{
			$presets = $this->cache->getVars();

			return is_array($presets) ? $presets : [];
		}

		if ($this->cache->startDataCache(self::CACHE_TTL, $cacheId, self::CACHE_DIR))
		{
			$this->taggedCache->startTagCache(self::CACHE_DIR);
			try
			{
				$this->taggedCache->registerTag(self::CACHE_TAG);
				$presets = $loader();
				$presets = is_array($presets) ? $presets : [];

				$this->cache->endDataCache($presets);
				$this->taggedCache->endTagCache();
			}
			catch (\Throwable $e)
			{
				$this->cache->abortDataCache();
				$this->taggedCache->abortTagCache();

				throw $e;
			}

			return $presets;
		}

		if ($this->cache->initCache(self::CACHE_TTL, $cacheId, self::CACHE_DIR))
		{
			$presets = $this->cache->getVars();

			return is_array($presets) ? $presets : [];
		}

		return [];
	}

	public function clean(): void
	{
		$this->taggedCache->clearByTag(self::CACHE_TAG);
	}

	private function getCacheId(): string
	{
		return self::CACHE_KEY . '_' . $this->featureFilter->getCacheContextId();
	}
}
