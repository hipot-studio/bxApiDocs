<?php

namespace Bitrix\Disk\Bitrix24Disk;

use Bitrix\Main\Data\Cache;

/**
 * Decisions of SubtreeStorageShare between the hits: objectId => whether the subtree may be replaced by its storage.
 *
 * A decision chooses only the form of a query, the boundary of the subtree and the rights stand in the query
 * itself: a stale one changes the cost and never the result. Negative decisions are kept as well.
 * The cache is an optimization only, so every storage failure reads as a miss.
 * @internal
 */
class SubtreeShareDecisionCache
{
	public const TTL = 3600;

	private const CACHE_DIR = '/disk/subtree_share/';

	/**
	 * @param int[] $objectIds
	 * @return array<int, bool> objectId => qualifies, only for the objects with a decision
	 */
	public function read(array $objectIds): array
	{
		$decisions = [];
		foreach ($objectIds as $objectId)
		{
			$objectId = (int)$objectId;
			try
			{
				$record = $this->readRecord($this->buildKey($objectId));
			}
			catch (\Throwable)
			{
				continue;
			}

			if (is_array($record) && is_bool($record['qualifies'] ?? null))
			{
				$decisions[$objectId] = $record['qualifies'];
			}
		}

		return $decisions;
	}

	/**
	 * @param array<int, bool> $decisions objectId => qualifies
	 */
	public function write(array $decisions): void
	{
		foreach ($decisions as $objectId => $qualifies)
		{
			try
			{
				$this->writeRecord($this->buildKey((int)$objectId), ['qualifies' => (bool)$qualifies]);
			}
			catch (\Throwable)
			{
			}
		}
	}

	/**
	 * @param int[] $objectIds
	 */
	public function forget(array $objectIds): void
	{
		foreach ($objectIds as $objectId)
		{
			$key = $this->buildKey((int)$objectId);
			try
			{
				Cache::createInstance()->clean(md5($key), $this->getDir($key));
			}
			catch (\Throwable)
			{
			}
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

	private function buildKey(int $objectId): string
	{
		return "subtree_share_{$objectId}";
	}

	private function getDir(string $key): string
	{
		return self::CACHE_DIR . substr(md5($key), 2, 2) . '/';
	}
}
