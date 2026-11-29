<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\DocumentPresence;

use Bitrix\Main\Data\Cache;

/**
 * Positive read verdicts of one presence scope: userId => moment of the live rights check.
 * Denials are never stored. The cache is an optimization only, so every storage failure reads as a miss.
 */
class ScopeReadVerdictCache
{
	public const TTL = 60;

	private const CACHE_DIR = '/disk/document_presence/roster/';

	private \Closure $clock;

	public function __construct(?callable $clock = null)
	{
		$this->clock = \Closure::fromCallable($clock ?? static fn(): int => time());
	}

	/**
	 * @param int $objectId The object the rights are checked on - a link itself rather than its real object.
	 */
	public function buildKey(int $objectId, int $attachedObjectId, int $versionId, string $accessType): string
	{
		return "{$accessType}.{$objectId}.{$attachedObjectId}.{$versionId}";
	}

	/**
	 * @return array<int, int> userId => checkedAt
	 */
	public function readFresh(string $key): array
	{
		try
		{
			$record = $this->readRecord($key);
		}
		catch (\Throwable)
		{
			return [];
		}

		if (!is_array($record) || !is_array($record['verdicts'] ?? null))
		{
			return [];
		}

		// Appending to the record restarts its storage TTL, so the age of each verdict is judged by the clock.
		return $this->filterFresh($record['verdicts'], ($this->clock)());
	}

	/**
	 * @param array<int, int> $freshVerdicts userId => checkedAt, kept as they are
	 * @param int[] $readableUserIds users that have just passed the live check
	 */
	public function storeReadable(string $key, array $freshVerdicts, array $readableUserIds): void
	{
		$now = ($this->clock)();
		$verdicts = $this->filterFresh($freshVerdicts, $now);
		foreach ($readableUserIds as $userId)
		{
			$userId = is_numeric($userId) ? (int)$userId : 0;
			if ($userId > 0)
			{
				$verdicts[$userId] = $now;
			}
		}

		if ($verdicts === [])
		{
			return;
		}

		try
		{
			$this->writeRecord($key, ['verdicts' => $verdicts]);
		}
		catch (\Throwable)
		{
		}
	}

	protected function readRecord(string $key): mixed
	{
		$cache = Cache::createInstance();
		if (!$cache->initCache(self::TTL, md5($key), $this->getDir($key)))
		{
			return null;
		}

		return $cache->getVars();
	}

	protected function writeRecord(string $key, array $record): void
	{
		$cache = Cache::createInstance();
		$cache->noOutput();
		$cache->forceRewriting(true);
		if ($cache->startDataCache(self::TTL, md5($key), $this->getDir($key)))
		{
			$cache->endDataCache($record);
		}
	}

	private function getDir(string $key): string
	{
		return self::CACHE_DIR . substr(md5($key), 2, 2) . '/';
	}

	/**
	 * @return array<int, int>
	 */
	private function filterFresh(array $verdicts, int $now): array
	{
		$fresh = [];
		foreach ($verdicts as $userId => $checkedAt)
		{
			if (
				is_int($userId)
				&& $userId > 0
				&& is_int($checkedAt)
				&& $checkedAt <= $now
				&& $now < $checkedAt + self::TTL
			)
			{
				$fresh[$userId] = $checkedAt;
			}
		}

		return $fresh;
	}
}
