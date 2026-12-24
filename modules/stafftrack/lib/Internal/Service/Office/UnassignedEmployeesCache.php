<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\Main\Application;
use Bitrix\Main\Data\Cache;

class UnassignedEmployeesCache
{
	private const CACHE_TTL = 3600;
	private const CACHE_DIR = '/stafftrack/unassigned_employees';
	private const CACHE_ID = 'has_unassigned_employees';
	private const COUNT_CACHE_ID = 'unassigned_employees_count';

	private static bool $isRepeatedCleanScheduled = false;

	/**
	 * @param callable(): bool $resolve
	 */
	public static function remember(callable $resolve): bool
	{
		$cache = Cache::createInstance();

		if ($cache->initCache(self::CACHE_TTL, self::CACHE_ID, self::CACHE_DIR))
		{
			$vars = $cache->getVars();
			if (is_array($vars) && is_bool($vars['hasUnassigned'] ?? null))
			{
				return $vars['hasUnassigned'];
			}
		}

		$hasUnassigned = $resolve();

		if ($cache->startDataCache(self::CACHE_TTL, self::CACHE_ID, self::CACHE_DIR))
		{
			$cache->endDataCache(['hasUnassigned' => $hasUnassigned]);
		}

		return $hasUnassigned;
	}

	/**
	 * @param callable(): int $resolve
	 */
	public static function rememberCount(callable $resolve): int
	{
		$cache = Cache::createInstance();

		if ($cache->initCache(self::CACHE_TTL, self::COUNT_CACHE_ID, self::CACHE_DIR))
		{
			$vars = $cache->getVars();
			if (is_array($vars) && is_int($vars['count'] ?? null))
			{
				return $vars['count'];
			}
		}

		$count = max(0, $resolve());

		if ($cache->startDataCache(self::CACHE_TTL, self::COUNT_CACHE_ID, self::CACHE_DIR))
		{
			$cache->endDataCache(['count' => $count]);
		}

		return $count;
	}

	public static function clean(): void
	{
		self::cleanAll();

		self::scheduleRepeatedClean();
	}

	private static function cleanAll(): void
	{
		$cache = Cache::createInstance();
		$cache->clean(self::CACHE_ID, self::CACHE_DIR);
		$cache->clean(self::COUNT_CACHE_ID, self::CACHE_DIR);
	}

	private static function scheduleRepeatedClean(): void
	{
		if (self::$isRepeatedCleanScheduled)
		{
			return;
		}

		self::$isRepeatedCleanScheduled = true;

		Application::getInstance()->addBackgroundJob(static function (): void {
			self::$isRepeatedCleanScheduled = false;
			self::cleanAll();
		});
	}
}
