<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlExpression;

class SearchBucketRepository
{
	private const PAGE_SIZE = 200;
	private const INCREMENT_PAGE_SIZE = 200;
	private const COUNT_PAGE_SIZE = 200;
	private const VERIFICATION_PAGE_SIZE = 200;
	private const SCAN_ROW_LIMIT = 500;

	/** @param array<int, array{FIELD_ID: string, KEY_HASH: string}> $pairs */
	public function recountTouched(int $runId, array $pairs, ?int $typeId = null): void
	{
		if ($pairs === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$conditions = [];
		foreach ($pairs as $pair)
		{
			$field = $helper->forSql($pair['FIELD_ID']);
			$hash = $helper->forSql($pair['KEY_HASH']);
			$conditions["(FIELD_ID = '{$field}' AND KEY_HASH = '{$hash}')"] = true;
		}
		$tables = $this->tablesForRun($runId, $typeId);
		foreach (array_chunk(array_keys($conditions), self::PAGE_SIZE) as $batch)
		{
			$this->recountBatch($runId, $batch, $tables);
		}
	}

	/** @param array<string, array{FIELD_ID: string, KEY_HASH: string, ITEM_COUNT: int}> $increments */
	public function incrementTouched(int $runId, array $increments, ?int $typeId = null): void
	{
		if ($increments === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = $this->tablesForRun($runId, $typeId)['bucket'];
		$count = $helper->quote('ITEM_COUNT');
		$storedCount = $helper->quote($tableName) . '.' . $count;
		$insertedCount = $connection->getType() === 'pgsql'
			? 'EXCLUDED.' . $count
			: 'VALUES(' . $count . ')';
		foreach (array_chunk($increments, self::INCREMENT_PAGE_SIZE) as $batch)
		{
			$selects = [];
			foreach ($batch as $increment)
			{
				$field = $helper->forSql($increment['FIELD_ID']);
				$hash = $helper->forSql($increment['KEY_HASH']);
				$delta = (int)$increment['ITEM_COUNT'];
				$selects[] = "SELECT {$runId} AS RUN_ID, '{$field}' AS FIELD_ID, '{$hash}' AS KEY_HASH,"
					. " {$delta} AS ITEM_COUNT";
			}

			$connection->queryExecute($helper->prepareMergeSelect(
				$tableName,
				['RUN_ID', 'FIELD_ID', 'KEY_HASH'],
				['RUN_ID', 'FIELD_ID', 'KEY_HASH', 'ITEM_COUNT'],
				'SELECT * FROM (' . implode(' UNION ALL ', $selects) . ') AS BUCKET_INCREMENTS',
				['ITEM_COUNT' => new SqlExpression($storedCount . ' + ' . $insertedCount)],
			));
		}
	}

	/** @param array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int}> $counts */
	public function replaceCounts(int $runId, array $counts, ?int $typeId = null): void
	{
		if ($counts === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$tableName = $this->tablesForRun($runId, $typeId)['bucket'];
		$count = $helper->quote('ITEM_COUNT');
		$insertedCount = $connection->getType() === 'pgsql'
			? 'EXCLUDED.' . $count
			: 'VALUES(' . $count . ')';
		foreach (array_chunk($counts, self::COUNT_PAGE_SIZE) as $batch)
		{
			$selects = [];
			foreach ($batch as $item)
			{
				$field = $helper->forSql($item['FIELD_ID']);
				$hash = $helper->forSql($item['KEY_HASH']);
				$itemCount = (int)$item['CNT'];
				$selects[] = "SELECT {$runId} AS RUN_ID, '{$field}' AS FIELD_ID, '{$hash}' AS KEY_HASH,"
					. " {$itemCount} AS ITEM_COUNT";
			}

			$connection->queryExecute($helper->prepareMergeSelect(
				$tableName,
				['RUN_ID', 'FIELD_ID', 'KEY_HASH'],
				['RUN_ID', 'FIELD_ID', 'KEY_HASH', 'ITEM_COUNT'],
				'SELECT * FROM (' . implode(' UNION ALL ', $selects) . ') AS BUCKET_COUNTS',
				['ITEM_COUNT' => new SqlExpression($insertedCount)],
			));
		}
	}

	/** @param string[] $conditions */
	private function recountBatch(int $runId, array $conditions, array $tables): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$predicate = 'RUN_ID = ' . $runId . ' AND (' . implode(' OR ', $conditions) . ')';
		$keyTable = $tables['key'];
		$bucketTable = $tables['bucket'];
		$select = 'SELECT RUN_ID, FIELD_ID, KEY_HASH, COUNT(DISTINCT ENTITY_ID)'
			. ' FROM ' . $keyTable . ' WHERE ' . $predicate . ' GROUP BY RUN_ID, FIELD_ID, KEY_HASH';
		$count = $helper->quote('ITEM_COUNT');
		$insertedCount = $connection->getType() === 'pgsql' ? 'EXCLUDED.' . $count : 'VALUES(' . $count . ')';

		// The caller owns the run lock and the transaction containing keys, counters and progress.
		$connection->queryExecute($helper->prepareMergeSelect(
			$bucketTable,
			['RUN_ID', 'FIELD_ID', 'KEY_HASH'],
			['RUN_ID', 'FIELD_ID', 'KEY_HASH', 'ITEM_COUNT'],
			$select,
			['ITEM_COUNT' => new SqlExpression($insertedCount)],
		));
		$connection->queryExecute('DELETE FROM ' . $bucketTable . ' WHERE ' . $predicate
			. ' AND NOT EXISTS (SELECT 1 FROM ' . $keyTable . ' K'
			. ' WHERE K.RUN_ID = ' . $bucketTable . '.RUN_ID'
			. ' AND K.FIELD_ID = ' . $bucketTable . '.FIELD_ID'
			. ' AND K.KEY_HASH = ' . $bucketTable . '.KEY_HASH)');
	}

	/** @return array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int}> */
	public function restorePage(int $runId, string $cursor, int $limit, ?int $typeId = null): array
	{
		$tables = $this->tablesForRun($runId, $typeId);
		$sql = 'SELECT FIELD_ID, KEY_HASH, COUNT(DISTINCT ENTITY_ID) AS CNT'
			. ' FROM ' . $tables['key']
			. ' WHERE RUN_ID = ' . $runId . $this->cursorPredicate($cursor)
			. ' GROUP BY FIELD_ID, KEY_HASH ORDER BY FIELD_ID ASC, KEY_HASH ASC'
			. ' LIMIT ' . $this->pageLimit($limit);

		return $this->fetchCounts($sql);
	}

	/** @return array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int, ITEM_COUNT: ?int}> */
	public function comparePage(int $runId, string $cursor, int $limit, ?int $typeId = null): array
	{
		$tables = $this->tablesForRun($runId, $typeId);
		$keyTable = $tables['key'];
		$bucketTable = $tables['bucket'];
		$predicate = ' WHERE RUN_ID = ' . $runId . $this->cursorPredicate($cursor);
		$branchLimit = $this->pageLimit($limit, self::VERIFICATION_PAGE_SIZE);
		$keyPairs = 'SELECT DISTINCT FIELD_ID, KEY_HASH FROM ' . $keyTable . $predicate
			. ' ORDER BY FIELD_ID ASC, KEY_HASH ASC LIMIT ' . $branchLimit;
		$bucketPairs = 'SELECT FIELD_ID, KEY_HASH FROM ' . $bucketTable . $predicate
			. ' ORDER BY FIELD_ID ASC, KEY_HASH ASC LIMIT ' . $branchLimit;
		$pairs = 'SELECT FIELD_ID, KEY_HASH FROM (' . $keyPairs . ') KEY_PAIRS'
			. ' UNION SELECT FIELD_ID, KEY_HASH FROM (' . $bucketPairs . ') BUCKET_PAIRS'
			. ' ORDER BY FIELD_ID ASC, KEY_HASH ASC LIMIT '
			. $this->pageLimit($limit, self::VERIFICATION_PAGE_SIZE);
		$sql = 'SELECT P.FIELD_ID, P.KEY_HASH, COUNT(DISTINCT K.ENTITY_ID) AS CNT, B.ITEM_COUNT'
			. ' FROM (' . $pairs . ') P'
			. ' LEFT JOIN ' . $keyTable . ' K ON K.RUN_ID = ' . $runId
			. ' AND K.FIELD_ID = P.FIELD_ID AND K.KEY_HASH = P.KEY_HASH'
			. ' LEFT JOIN ' . $bucketTable . ' B ON B.RUN_ID = ' . $runId
			. ' AND B.FIELD_ID = P.FIELD_ID AND B.KEY_HASH = P.KEY_HASH'
			. ' GROUP BY P.FIELD_ID, P.KEY_HASH, B.ITEM_COUNT ORDER BY P.FIELD_ID ASC, P.KEY_HASH ASC';

		$rows = $this->fetchCounts($sql);
		foreach ($rows as &$row)
		{
			$row['ITEM_COUNT'] = $row['ITEM_COUNT'] === null ? null : (int)$row['ITEM_COUNT'];
		}
		unset($row);

		return $rows;
	}

	/**
	 * Scans at most SCAN_ROW_LIMIT physical key rows, including duplicate values of one entity.
	 * The cursor carries the last row and the distinct count for an unfinished bucket.
	 *
	 * @return array{cursor: string, done: bool, counts: array}
	 */
	public function scanPage(int $runId, string $cursor, bool $includeBuckets, ?int $typeId = null): array
	{
		$tables = $this->tablesForRun($runId, $typeId);
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$parts = explode('|', $cursor);
		$active = count($parts) === 6;
		$field = $active ? $parts[0] : '';
		$hash = $active ? $parts[1] : '';
		$entityId = $active ? (int)$parts[2] : 0;
		$valueHash = $active ? $parts[3] : '';
		$count = $active ? (int)$parts[4] : 0;
		$expected = $active && $parts[5] !== 'n' ? (int)$parts[5] : null;
		$pairCursor = $active ? SearchKeyRepository::buildCursor($field, $hash) : $cursor;
		$pairPredicate = $this->cursorPredicate($pairCursor);
		$keyPredicate = $pairPredicate;
		if ($active)
		{
			$quotedField = $helper->forSql($field);
			$quotedHash = $helper->forSql($hash);
			$quotedValueHash = $helper->forSql($valueHash);
			$keyPredicate = ' AND ((' . substr($pairPredicate, 5) . ')'
				. " OR (FIELD_ID = '{$quotedField}' AND KEY_HASH = '{$quotedHash}'"
				. " AND (ENTITY_ID > {$entityId} OR (ENTITY_ID = {$entityId} AND VALUE_HASH > '{$quotedValueHash}'))))";
		}

		$keyRows = 'SELECT FIELD_ID, KEY_HASH, ENTITY_ID, VALUE_HASH, NULLIF(0, 0) AS ITEM_COUNT FROM '
			. $tables['key'] . ' WHERE RUN_ID = ' . $runId . $keyPredicate
			. ' ORDER BY FIELD_ID, KEY_HASH, ENTITY_ID, VALUE_HASH LIMIT ' . self::SCAN_ROW_LIMIT;
		$sql = 'SELECT FIELD_ID, KEY_HASH, ENTITY_ID, VALUE_HASH, ITEM_COUNT FROM (' . $keyRows . ') K';
		if ($includeBuckets)
		{
			$bucketRows = "SELECT FIELD_ID, KEY_HASH, 0 AS ENTITY_ID, '' AS VALUE_HASH, ITEM_COUNT FROM "
				. $tables['bucket'] . ' WHERE RUN_ID = ' . $runId . $pairPredicate
				. ' ORDER BY FIELD_ID, KEY_HASH LIMIT ' . self::SCAN_ROW_LIMIT;
			$sql .= ' UNION ALL SELECT FIELD_ID, KEY_HASH, ENTITY_ID, VALUE_HASH, ITEM_COUNT FROM ('
				. $bucketRows . ') B';
		}
		$sql .= ' ORDER BY FIELD_ID, KEY_HASH, ENTITY_ID, VALUE_HASH LIMIT ' . self::SCAN_ROW_LIMIT;
		$rows = $connection->query($sql)->fetchAll();
		$counts = [];
		$after = $pairCursor;
		foreach ($rows as $row)
		{
			$rowField = (string)$row['FIELD_ID'];
			$rowHash = (string)$row['KEY_HASH'];
			if ($active && ($rowField !== $field || $rowHash !== $hash))
			{
				$counts[] = ['FIELD_ID' => $field, 'KEY_HASH' => $hash, 'CNT' => $count, 'ITEM_COUNT' => $expected];
				$after = SearchKeyRepository::buildCursor($field, $hash);
				$active = false;
			}
			if (!$active)
			{
				$field = $rowField;
				$hash = $rowHash;
				$entityId = 0;
				$valueHash = '';
				$count = 0;
				$expected = null;
				$active = true;
			}
			$rowEntityId = (int)$row['ENTITY_ID'];
			if ($rowEntityId === 0)
			{
				$expected = (int)$row['ITEM_COUNT'];
			}
			else
			{
				if ($rowEntityId !== $entityId)
				{
					++$count;
				}
				$entityId = $rowEntityId;
				$valueHash = (string)$row['VALUE_HASH'];
			}
		}
		if ($active && count($rows) < self::SCAN_ROW_LIMIT)
		{
			$counts[] = ['FIELD_ID' => $field, 'KEY_HASH' => $hash, 'CNT' => $count, 'ITEM_COUNT' => $expected];
			$after = SearchKeyRepository::buildCursor($field, $hash);
			$active = false;
		}
		if ($active)
		{
			$after = implode('|', [$field, $hash, $entityId, $valueHash, $count, $expected ?? 'n']);
		}

		return ['cursor' => $after, 'done' => $rows === [] && $counts === [], 'counts' => $counts];
	}

	public function countBuckets(int $runId, ?int $typeId = null): int
	{
		$bucketTable = $this->tablesForRun($runId, $typeId)['bucket'];
		$row = Application::getConnection()->query(
			'SELECT COUNT(*) AS CNT FROM ' . $bucketTable . ' WHERE RUN_ID = ' . $runId . ' AND ITEM_COUNT >= 2',
		)->fetch();

		return (int)$row['CNT'];
	}

	/** @return array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int}> */
	public function getBuckets(int $runId, string $cursor, int $limit, ?int $typeId = null): array
	{
		$bucketTable = $this->tablesForRun($runId, $typeId)['bucket'];
		$sql = 'SELECT FIELD_ID, KEY_HASH, ITEM_COUNT AS CNT FROM ' . $bucketTable
			. ' WHERE RUN_ID = ' . $runId . ' AND ITEM_COUNT >= 2' . $this->cursorPredicate($cursor)
			. ' ORDER BY FIELD_ID ASC, KEY_HASH ASC LIMIT ' . $this->pageLimit($limit);

		return $this->fetchCounts($sql);
	}

	private function cursorPredicate(string $cursor): string
	{
		if ($cursor === '')
		{
			return '';
		}

		[$field, $hash] = SearchKeyRepository::parseCursor($cursor);
		$helper = Application::getConnection()->getSqlHelper();
		$field = $helper->forSql($field);
		$hash = $helper->forSql($hash);

		return " AND (FIELD_ID > '{$field}' OR (FIELD_ID = '{$field}' AND KEY_HASH > '{$hash}'))";
	}

	private function pageLimit(int $limit, int $maximum = self::PAGE_SIZE): int
	{
		if ($limit < 1)
		{
			throw new \InvalidArgumentException('Bucket page limit must be positive');
		}

		return min($limit, $maximum);
	}

	private function fetchCounts(string $sql): array
	{
		$rows = Application::getConnection()->query($sql)->fetchAll();
		foreach ($rows as &$row)
		{
			$row['CNT'] = (int)$row['CNT'];
		}
		unset($row);

		return $rows;
	}

	private function tablesForRun(int $runId, ?int $typeId = null): array
	{
		if ($typeId === null)
		{
			$run = SearchRunTable::query()
				->setSelect(['ENTITY_TYPE_ID'])
				->where('ID', $runId)
				->fetch();
			if (!is_array($run))
			{
				throw new \UnexpectedValueException('Duplicate search run does not exist');
			}

			$typeId = (int)$run['ENTITY_TYPE_ID'];
			if (!(new SearchStorageSchema())->exists($typeId))
			{
				throw new \UnexpectedValueException('Duplicate search storage is incomplete');
			}
		}

		return [
			'key' => SearchTableFactory::tableNameForType($typeId, 'key'),
			'bucket' => SearchTableFactory::tableNameForType($typeId, 'bucket'),
		];
	}
}
