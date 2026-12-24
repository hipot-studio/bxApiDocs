<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Repository\Catalog;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ManagedCache;

final class AppLinkCache
{
	private const TTL = 2592000;
	private const TABLE_ID = 'vibecodeconnector_app_link';

	private readonly ManagedCache $managedCache;

	public function __construct()
	{
		$this->managedCache = Application::getInstance()->getManagedCache();
	}

	/** @return array<string, int> */
	public function remember(string $host, callable $compute): array
	{
		$cacheId = md5($host);
		if ($this->managedCache->read(self::TTL, $cacheId, self::TABLE_ID))
		{
			$cached = $this->managedCache->get($cacheId);
			if (is_array($cached))
			{
				return $cached;
			}
		}

		$paths = $compute();
		if ($paths !== null)
		{
			$this->managedCache->set($cacheId, $paths);
		}

		return $paths ?? [];
	}

	public function forgetAll(): void
	{
		$this->managedCache->cleanDir(self::TABLE_ID);
		Application::getInstance()->addBackgroundJob(fn () => $this->managedCache->cleanDir(self::TABLE_ID));
	}
}
