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

	public function remember(string $host, string $path, callable $compute): ?int
	{
		$cacheId = md5($host . '|' . $path);
		if ($this->managedCache->read(self::TTL, $cacheId, self::TABLE_ID))
		{
			$cached = $this->managedCache->get($cacheId);
			if (is_int($cached))
			{
				return $cached ?: null;
			}
		}

		$id = $compute();
		if ($id !== null)
		{
			$this->managedCache->set($cacheId, $id);
		}

		return $id ?: null;
	}

	public function forgetAll(): void
	{
		$this->managedCache->cleanDir(self::TABLE_ID);
		Application::getInstance()->addBackgroundJob(fn () => $this->managedCache->cleanDir(self::TABLE_ID));
	}
}
