<?php

namespace Bitrix\Disk\Bitrix24Disk;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;

/**
 * Tells whether the subtree of an object may be replaced by its storage when the snapshot selects candidates.
 *
 * The root of a storage is the storage itself. Any other object qualifies when its subtree holds at least
 * half of the objects of its storage and is not smaller than a few batches of candidates: the rows of the
 * storage then are mostly the rows of the subtree, and a selection by the storage index costs about the same
 * as by the subtree, without the scan of the closure. The storage is read no further than twice the subtree,
 * so a small folder of a huge storage pays for its own subtree only. One level of targets is estimated by two
 * statements, and no more than a budget of targets per call; the rest go by the closure.
 *
 * Scope: the answers are memoized for the life of the instance, that is of its owner (the legacy storage of
 * one request, the path resolver). The decisions of the non-roots are kept between the hits in the cache of
 * decisions: they choose only the form of a query, so a stale one changes the cost and not the result.
 * The storage itself is read off the object on every call.
 * @internal
 */
final class SubtreeStorageShare
{
	/** The subtree qualifies when the storage holds at most this many times its objects. */
	private const MIN_SHARE_DENOMINATOR = 2;
	/** Four batches of candidates by the storage: a smaller subtree is cheap enough by the closure. */
	private const MIN_SUBTREE_SIZE = 2000;
	/** Targets estimated by one call; the ones over it go by the closure until the next hit. */
	private const MAX_ESTIMATED_PER_CALL = 20;

	private Connection $connection;
	private SubtreeShareDecisionCache $decisionCache;
	private int $minSubtreeSize;
	/** @var array<int, int|null> objectId => storageId or null */
	private array $storageIdByObjectId = [];

	/**
	 * @param int $minSubtreeSize lowered by the fixtures of tests only.
	 */
	public function __construct(
		?SubtreeShareDecisionCache $decisionCache = null,
		int $minSubtreeSize = self::MIN_SUBTREE_SIZE,
	)
	{
		$this->connection = Application::getConnection();
		$this->decisionCache = $decisionCache ?? new SubtreeShareDecisionCache();
		$this->minSubtreeSize = $minSubtreeSize;
	}

	public function getStorageIdForSubtree(int $objectId): ?int
	{
		return $this->getStorageIdsForSubtrees([$objectId])[$objectId] ?? null;
	}

	/**
	 * @param int[] $objectIds
	 * @return array<int, int> objectId => storageId, only for the objects whose subtree may be replaced
	 */
	public function getStorageIdsForSubtrees(array $objectIds): array
	{
		$objectIds = array_values(array_unique(array_filter(
			array_map('intval', $objectIds),
			static fn(int $id): bool => $id > 0,
		)));

		$unknownIds = array_values(array_filter(
			$objectIds,
			fn(int $id): bool => !array_key_exists($id, $this->storageIdByObjectId),
		));
		if ($unknownIds)
		{
			$this->resolve($unknownIds);
		}

		$storageIds = [];
		foreach ($objectIds as $objectId)
		{
			if (isset($this->storageIdByObjectId[$objectId]))
			{
				$storageIds[$objectId] = $this->storageIdByObjectId[$objectId];
			}
		}

		return $storageIds;
	}

	/**
	 * @param int[] $objectIds
	 */
	private function resolve(array $objectIds): void
	{
		$inList = implode(',', $objectIds);
		$rows = $this->connection->query("
			SELECT o.ID, o.STORAGE_ID, s.ID AS ROOT_OF_STORAGE_ID
			FROM b_disk_object o
			LEFT JOIN b_disk_storage s ON s.ID = o.STORAGE_ID AND s.ROOT_OBJECT_ID = o.ID
			WHERE o.ID IN ({$inList})
		");

		$found = [];
		/** @var array<int, int> $storageIdOfNonRoot objectId => storageId */
		$storageIdOfNonRoot = [];
		foreach ($rows as $row)
		{
			$objectId = (int)$row['ID'];
			$storageId = (int)$row['STORAGE_ID'];
			if ($storageId <= 0)
			{
				continue;
			}
			if (!empty($row['ROOT_OF_STORAGE_ID']))
			{
				$found[$objectId] = $storageId;
				continue;
			}

			$storageIdOfNonRoot[$objectId] = $storageId;
		}

		$decisions = $storageIdOfNonRoot ? $this->decisionCache->read(array_keys($storageIdOfNonRoot)) : [];
		$unestimated = array_diff_key($storageIdOfNonRoot, $decisions);
		ksort($unestimated);
		$estimated = $this->estimate(array_slice($unestimated, 0, self::MAX_ESTIMATED_PER_CALL, true));
		if ($estimated)
		{
			$this->decisionCache->write($estimated);
		}

		foreach ($estimated + $decisions as $objectId => $qualifies)
		{
			if ($qualifies && isset($storageIdOfNonRoot[$objectId]))
			{
				$found[$objectId] = $storageIdOfNonRoot[$objectId];
			}
		}

		foreach ($objectIds as $objectId)
		{
			$this->storageIdByObjectId[$objectId] = $found[$objectId] ?? null;
		}
	}

	/**
	 * @param array<int, int> $storageIdByObjectId the non-roots to estimate: objectId => storageId
	 * @return array<int, bool> objectId => qualifies
	 */
	private function estimate(array $storageIdByObjectId): array
	{
		if (!$storageIdByObjectId)
		{
			return [];
		}

		$subtreeSizes = $this->countSubtrees(array_keys($storageIdByObjectId));

		$decisions = [];
		$storageReads = [];
		foreach ($storageIdByObjectId as $objectId => $storageId)
		{
			$subtreeSize = $subtreeSizes[$objectId] ?? 0;
			if ($subtreeSize <= 0 || $subtreeSize < $this->minSubtreeSize)
			{
				$decisions[$objectId] = false;
				continue;
			}

			$decisions[$objectId] = true;
			$maxStorageSize = self::MIN_SHARE_DENOMINATOR * $subtreeSize;
			// A row past twice the subtree means the storage is bigger: it is never read further.
			$storageReads[] = "(SELECT {$objectId} AS OBJECT_ID FROM b_disk_object"
				. " WHERE STORAGE_ID = {$storageId} LIMIT 1 OFFSET {$maxStorageSize})";
		}

		if ($storageReads)
		{
			foreach ($this->connection->query(implode(' UNION ALL ', $storageReads)) as $row)
			{
				$decisions[(int)$row['OBJECT_ID']] = false;
			}
		}

		return $decisions;
	}

	/**
	 * @param int[] $objectIds
	 * @return array<int, int> objectId => count of the objects of its subtree, itself included
	 */
	private function countSubtrees(array $objectIds): array
	{
		$inList = implode(',', $objectIds);
		$rows = $this->connection->query("
			SELECT PARENT_ID, COUNT(*) AS CNT
			FROM b_disk_object_path
			WHERE PARENT_ID IN ({$inList})
			GROUP BY PARENT_ID
		");

		$sizes = [];
		foreach ($rows as $row)
		{
			$sizes[(int)$row['PARENT_ID']] = (int)$row['CNT'];
		}

		return $sizes;
	}
}
