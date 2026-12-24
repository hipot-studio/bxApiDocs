<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Cache;

use Bitrix\AiAssistant\Config\Configuration;
use Bitrix\Main\Data;
use Bitrix\Main\ModuleManager;

class Cache
{
	private string $baseDir = 'aiassistant';

	private int $defaultTtl = 3600 * 24;
	private Data\Cache $cacheInstance;

	public function __construct(
		private readonly Configuration $config,
	)
	{
		$this->cacheInstance = Data\Cache::createInstance();
	}

	public function get(string $key, callable $retrieveFunction, string $id = '', ?int $ttl = null): mixed
	{
		if (!$this->shouldUseCache())
		{
			return $retrieveFunction();
		}

		$cacheId = $this->getCacheId($key, $id);
		$cachePath = $this->getCachePath($key);
		$ttl ??= $this->defaultTtl;

		if ($this->cacheInstance->initCache($ttl, $cacheId, $cachePath))
		{
			return $this->cacheInstance->getVars();
		}

		$this->cacheInstance->startDataCache();

		try
		{
			$result = $retrieveFunction();
			$this->cacheInstance->endDataCache($result);

			return $result;
		}
		catch (\Throwable $e)
		{
			$this->cacheInstance->abortDataCache();
			throw $e;
		}
	}

	public function set(string $key, mixed $value, string $id = '', ?int $ttl = null): void
	{
		if (!$this->shouldUseCache())
		{
			return;
		}

		$cacheId = $this->getCacheId($key, $id);
		$cachePath = $this->getCachePath($key);
		$ttl ??= $this->defaultTtl;
		if ((int)$ttl <= 0)
		{
			return;
		}

		if ($this->cacheInstance->initCache($ttl, $cacheId, $cachePath))
		{
			return; // already present
		}

		$this->cacheInstance->startDataCache();
		try
		{
			$this->cacheInstance->endDataCache($value);
		}
		catch (\Throwable $e)
		{
			$this->cacheInstance->abortDataCache();
			throw $e;
		}
	}

	public function getExisting(string $key, string $id = '', ?int $ttl = null): mixed
	{
		if (!$this->shouldUseCache())
		{
			return null;
		}

		$cacheId = $this->getCacheId($key, $id);
		$cachePath = $this->getCachePath($key);
		$ttl ??= $this->defaultTtl;

		if ($this->cacheInstance->initCache($ttl, $cacheId, $cachePath))
		{
			return $this->cacheInstance->getVars();
		}

		return null;
	}

	public function remove(string $key, string $id = ''): void
	{
		$cacheId = $this->getCacheId($key, $id);
		$cachePath = $this->getCachePath($key);

		$this->cacheInstance->clean($cacheId, $cachePath);
	}

	public function clearAll(): void
	{
		$this->cacheInstance->cleanDir($this->baseDir);
	}

	private function getCacheId(string $key, string $id = ''): string
	{
		return $key . '_' . $this->getModulesCacheHash() . ($id ? '_' . $id : '');
	}

	protected function getCachePath(string $key): string
	{
		return $this->baseDir . '/' . substr(md5($key), 0, 2);
	}

	protected function getModulesCacheHash(): string
	{
		/**
		 * Already sorted by module ID
		 */
		$installedModules = ModuleManager::getInstalledModules();
		$installedModules = array_map(function ($moduleId) {
			return $moduleId . ModuleManager::getVersion($moduleId);
		}, array_keys($installedModules));

		return md5(implode('', $installedModules));
	}

	protected function shouldUseCache(): bool
	{
		return $this->config->getValue('should_use_cache') !== 'N';
	}
}
