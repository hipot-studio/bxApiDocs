<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Repository\Duplicate;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\ValuePair;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchRunTable;
use Bitrix\Crm\V2\Internal\Model\Duplicate\SearchTableFactory;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchRunDiagnostics;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchBucketStorage;
use Bitrix\Crm\V2\Internal\Service\Duplicate\SearchStorageSchema;
use Bitrix\Crm\V2\Internal\Service\Duplicate\RefreshPayloadBudget;
use Bitrix\Main\Application;

final class SearchKeyRepository
{
	private const MAX_BUCKET_PORTION_SIZE = 200;

	/** @return array<int, array> */
	public function getEntityValueRowsPage(
		int $runId, int $entityId, int $afterId, int $limit = 64, ?string $fieldId = null, ?array $hashes = null,
	): array
	{
		if ($hashes === [])
		{
			return [];
		}
		$table = $this->keyTableForRun($runId);
		$query = $table::query()->setSelect(['ID'])
			->where('RUN_ID', $runId)->where('ENTITY_ID', $entityId)->where('ID', '>', $afterId);
		if ($hashes !== null)
		{
			$query->where('FIELD_ID', $fieldId)->whereIn('KEY_HASH', $hashes);
		}
		// Sorting IDs never materializes the entity's complete text payload on PostgreSQL.
		$ids = array_column($query->setOrder(['ID' => 'ASC'])->setLimit($limit)->fetchAll(), 'ID');
		if ($ids === [])
		{
			return [];
		}
		return $table::query()
			->setSelect(['ID', 'ENTITY_ID', 'FIELD_ID', 'ORIGINAL_VALUE', 'NORMALIZED_VALUE'])
			->where('RUN_ID', $runId)->where('ENTITY_ID', $entityId)->whereIn('ID', $ids)
			->setOrder(['ID' => 'ASC'])->setLimit($limit)->fetchAll();
	}

	/** @return array<int, array> */
	public function getValueRowsByIds(int $runId, array $ids): array
	{
		if ($ids === [])
		{
			return [];
		}
		$table = $this->keyTableForRun($runId);
		$rows = $table::query()
			->setSelect(['ID', 'ENTITY_ID', 'FIELD_ID', 'ORIGINAL_VALUE', 'NORMALIZED_VALUE'])
			->where('RUN_ID', $runId)->whereIn('ID', $ids)->setLimit(SearchRule::MAX_CONDITIONS * 2)->fetchAll();
		return array_column($rows, null, 'ID');
	}

	// A null byte is not allowed in a text value on PostgreSQL, and the delivery supports two
	// databases. A vertical bar cannot occur in either half: on the left a rule field identifier
	// (a CRM field name, a UF_CRM_… name or a synthetic FM.PHONE), on the right an md5 digest.
	public const CURSOR_SEPARATOR = '|';

	public static function buildCursor(string $fieldId, string $keyHash): string
	{
		return $fieldId . self::CURSOR_SEPARATOR . $keyHash;
	}

	/** @return array{0: string, 1: string} */
	public static function parseCursor(string $cursorKey): array
	{
		if ($cursorKey === '')
		{
			return ['', ''];
		}

		$parts = explode(self::CURSOR_SEPARATOR, $cursorKey, 2);

		return [$parts[0], $parts[1] ?? ''];
	}

	/** @param array<int, array{FIELD_ID: string, KEY_HASH: string, ENTITY_ID: int}> $rows
	 * @return array<string, array{FIELD_ID: string, KEY_HASH: string, ITEM_COUNT: int}>
	 */
	public function addBatch(int $runId, array $rows, ?int $typeId = null): array
	{
		$rowsByKey = [];
		foreach ($rows as $row)
		{
			$valueHash = $this->valueHash($row);
			$rowsByKey[serialize([$runId, $row['FIELD_ID'], $row['KEY_HASH'], $row['ENTITY_ID'], $valueHash])] = $row;
		}
		if ($rowsByKey === [])
		{
			return [];
		}
		$keyTable = $this->keyTableForRun($runId, $typeId);

		$touched = [];
		foreach ($rowsByKey as $row)
		{
			$identity = serialize([$row['FIELD_ID'], $row['KEY_HASH'], $row['ENTITY_ID']]);
			$touched[$identity] = $row;
		}
		$existingBuckets = [];
		$filter = \Bitrix\Main\ORM\Query\Query::filter()->logic('or');
		foreach ($touched as $row)
		{
			$filter->where(\Bitrix\Main\ORM\Query\Query::filter()
				->where('FIELD_ID', $row['FIELD_ID'])
				->where('KEY_HASH', $row['KEY_HASH'])
				->where('ENTITY_ID', $row['ENTITY_ID']));
		}
		foreach ($keyTable::query()
			->setSelect(['FIELD_ID', 'KEY_HASH', 'ENTITY_ID'])
			->setDistinct()
			->where('RUN_ID', $runId)
			->where($filter)
			->fetchAll() as $row
		)
		{
			$existingBuckets[serialize([$row['FIELD_ID'], $row['KEY_HASH'], (int)$row['ENTITY_ID']])] = true;
		}

		$increments = [];
		foreach ($touched as $identity => $row)
		{
			if (!isset($existingBuckets[$identity]))
			{
				$bucket = serialize([$row['FIELD_ID'], $row['KEY_HASH']]);
				$increments[$bucket] ??= ['FIELD_ID' => $row['FIELD_ID'], 'KEY_HASH' => $row['KEY_HASH'], 'ITEM_COUNT' => 0];
				++$increments[$bucket]['ITEM_COUNT'];
			}
		}

		$diagnostics = SearchRunDiagnostics::current();
		if ($diagnostics !== null)
		{
			$diagnostics->scopedOperation(
				'addKeyBatch',
				fn() => $this->mergeBatch($runId, $rows, $keyTable),
				count($rows),
			);
			return $increments;
		}

		$this->mergeBatch($runId, $rows, $keyTable);

		return $increments;
	}

	private function mergeBatch(int $runId, array $rows, string $keyTable): void
	{
		if ($rows === [])
		{
			return;
		}

		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();

		$rowsByKey = [];
		foreach ($rows as $row)
		{
			$valueHash = $this->valueHash($row);
			$rowsByKey[serialize([$runId, $row['FIELD_ID'], $row['KEY_HASH'], $row['ENTITY_ID'], $valueHash])] = [
				'RUN_ID' => $runId,
				'FIELD_ID' => $row['FIELD_ID'],
				'KEY_HASH' => $row['KEY_HASH'],
				'VALUE_HASH' => $valueHash,
				'ENTITY_ID' => $row['ENTITY_ID'],
				'ORIGINAL_VALUE' => $row['ORIGINAL_VALUE'],
				'NORMALIZED_VALUE' => $row['NORMALIZED_VALUE'],
			];
		}
		$insertRows = array_values($rowsByKey);

		// The cursor is saved after the keys, so a crash inside a pass replays the same range:
		// merge semantics keep the replay free of primary key conflicts on both supported databases.
		$queries = $helper->prepareMergeMultiple(
			$keyTable::getTableName(),
			['RUN_ID', 'FIELD_ID', 'KEY_HASH', 'ENTITY_ID', 'VALUE_HASH'],
			$insertRows,
		);

		foreach ($queries as $query)
		{
			$connection->queryExecute($query);
		}
	}

	private function valueHash(array $row): string
	{
		return md5(serialize([$row['ORIGINAL_VALUE'], $row['NORMALIZED_VALUE']]));
	}

	/** @return array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int}> */
	public function getBuckets(int $runId, string $cursorKey, int $limit): array
	{
		$diagnostics = SearchRunDiagnostics::current();
		if ($diagnostics !== null)
		{
			return $diagnostics->scopedOperation(
				'getBuckets',
				fn() => $this->fetchBuckets($runId, $cursorKey, $limit),
				static fn(mixed $buckets): int => is_array($buckets) ? count($buckets) : 0,
			);
		}

		return $this->fetchBuckets($runId, $cursorKey, $limit);
	}

	/** @return array<int, array{FIELD_ID: string, KEY_HASH: string, CNT: int}> */
	private function fetchBuckets(int $runId, string $cursorKey, int $limit): array
	{
		return (new SearchBucketRepository())->getBuckets($runId, $cursorKey, $limit);
	}

	/**
	 * @param array<int, array{FIELD_ID: string, KEY_HASH: string}> $buckets
	 * @return array<string, array<int, array{ENTITY_ID: int}>> cursor => rows
	 */
	public function getBucketRowsForBuckets(int $runId, array $buckets): array
	{
		if ($buckets === [])
		{
			return [];
		}
		$keyTable = $this->keyTableForRun($runId);
		$hashesByField = [];
		foreach ($buckets as $bucket)
		{
			$hashesByField[$bucket['FIELD_ID']][] = $bucket['KEY_HASH'];
		}

		$byBucket = [];
		foreach ($hashesByField as $fieldId => $hashes)
		{
			$rows = $keyTable::query()
				->setDistinct()
				->addSelect('FIELD_ID')
				->addSelect('KEY_HASH')
				->addSelect('ENTITY_ID')
				->where('RUN_ID', $runId)
				->where('FIELD_ID', $fieldId)
				->whereIn('KEY_HASH', array_unique($hashes))
				->fetchAll()
			;

			foreach ($rows as $row)
			{
				$cursor = self::buildCursor((string)$row['FIELD_ID'], (string)$row['KEY_HASH']);
				$byBucket[$cursor][] = ['ENTITY_ID' => (int)$row['ENTITY_ID']];
			}
		}

		return $byBucket;
	}

	/** @return array<int, array{ENTITY_ID: int}> */
	public function getBucketRowsPortion(int $runId, string $fieldId, string $keyHash, int $limit): array
	{
		$keyTable = $this->keyTableForRun($runId);
		$rows = $keyTable::query()
			->setSelect(['ENTITY_ID'])
			->setDistinct()
			->where('RUN_ID', $runId)
			->where('FIELD_ID', $fieldId)
			->where('KEY_HASH', $keyHash)
			->setOrder(['ENTITY_ID' => 'ASC'])
			->setLimit(max(1, min(self::MAX_BUCKET_PORTION_SIZE, $limit)))
			->fetchAll()
		;

		return array_map(static fn(array $row): array => ['ENTITY_ID' => (int)$row['ENTITY_ID']], $rows);
	}

	/**
	 * One query for the whole list: the in-memory bucket split compares records across every rule
	 * field, not only the field of the bucket it is walking.
	 *
	 * Each value keeps both forms it was stored with — a value written by an `exact` condition and
	 * one written by any other condition on the very same field end up as two rows sharing the
	 * same FIELD_ID, and the caller ({@see PairMatcher}) is the one that knows, per rule condition,
	 * which form to read.
	 *
	 * @param int[] $entityIds
	 * @return array<int, array<string, ValuePair[]>> entityId => fieldId => value pairs
	 */
	public function getValuesByEntities(int $runId, array $entityIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}

		$diagnostics = SearchRunDiagnostics::current();
		$keyTable = $this->keyTableForRun($runId);
		$query = $keyTable::query()
			->addSelect('ENTITY_ID')
			->addSelect('FIELD_ID')
			->addSelect('ORIGINAL_VALUE')
			->addSelect('NORMALIZED_VALUE')
			->where('RUN_ID', $runId)
			->whereIn('ENTITY_ID', $entityIds)
			->addOrder('ENTITY_ID', 'ASC')
			->addOrder('ID', 'ASC')
		;
		$fetchStartedAt = $diagnostics ? hrtime(true) : 0;
		$rows = $query->fetchAll();
		$diagnostics?->recordValueFetch($fetchStartedAt);
		$hydrateStartedAt = $diagnostics ? hrtime(true) : 0;
		$diagnostics?->observeValueRows($rows);

		$values = [];
		$seen = [];
		foreach ($rows as $row)
		{
			$entityId = (int)$row['ENTITY_ID'];
			$fieldId = (string)$row['FIELD_ID'];
			$original = (string)$row['ORIGINAL_VALUE'];
			$normalized = (string)$row['NORMALIZED_VALUE'];

			// The same value can reach this table twice under one FIELD_ID — once from an `exact`
			// condition's key row, once from another condition's on the same field — and both rows
			// carry the identical pair. Deduplicated by the pair as a whole, not by either form
			// alone: two distinct original values that happen to share a normalized form must both
			// survive.
			$dedupKey = $entityId . "\0" . $fieldId . "\0" . $original . "\0" . $normalized;
			if (isset($seen[$dedupKey]))
			{
				continue;
			}

			$seen[$dedupKey] = true;
			$values[$entityId][$fieldId][] = new ValuePair($original, $normalized);
		}
		$diagnostics?->recordValueHydration($hydrateStartedAt);

		return $values;
	}

	/** Reserve the payload before either key values or their hash rows are materialized. */
	public function reserveRefreshPayload(int $runId, array $entityIds, RefreshPayloadBudget $budget): void
	{
		if ($entityIds === [])
		{
			return;
		}
		$table = $this->keyTableForRun($runId);
		$row = $table::query()
			->registerRuntimeField(new \Bitrix\Main\ORM\Fields\ExpressionField('PAYLOAD_COUNT', 'COUNT(*)'))
			->registerRuntimeField(new \Bitrix\Main\ORM\Fields\ExpressionField(
				'PAYLOAD_BYTES',
				'SUM(OCTET_LENGTH(%s) + OCTET_LENGTH(%s))',
				['ORIGINAL_VALUE', 'NORMALIZED_VALUE'],
			))
			->setSelect(['PAYLOAD_COUNT', 'PAYLOAD_BYTES'])
			->where('RUN_ID', $runId)
			->whereIn('ENTITY_ID', $entityIds)
			->fetch()
		;
		$budget->consume((int)$row['PAYLOAD_COUNT'], (int)$row['PAYLOAD_BYTES']);
	}

	/**
	 * @param int[] $entityIds
	 * @return array<int, array<string, array<string, true>>> entityId => fieldId => keyHash => true
	 */
	public function getRowsByEntities(int $runId, array $entityIds): array
	{
		if ($entityIds === [])
		{
			return [];
		}

		$rowsByEntity = [];
		$keyTable = $this->keyTableForRun($runId);
		foreach (array_chunk(array_values(array_unique($entityIds)), 500) as $chunk)
		{
			foreach ($keyTable::query()
				->setSelect(['ENTITY_ID', 'FIELD_ID', 'KEY_HASH'])
				->where('RUN_ID', $runId)
				->whereIn('ENTITY_ID', $chunk)
				->fetchAll() as $row
			)
			{
				$rowsByEntity[(int)$row['ENTITY_ID']][(string)$row['FIELD_ID']][(string)$row['KEY_HASH']] = true;
			}
		}

		return $rowsByEntity;
	}

	/** Cleans expired key and counter storage, leaving result groups and the run untouched.
	 * @param int[]|null $runIds optional run scope
	 */
	public function deleteExpired(int $ttlSeconds, ?array $runIds = null): int
	{
		$threshold = time() - $ttlSeconds;
		$storage = new SearchBucketStorage();
		$deleted = 0;
		foreach ($storage->getExpiredRunIds($threshold, $runIds) as $runId)
		{
			if ($storage->cleanupPage($runId, 'ttl', $threshold, false))
			{
				++$deleted;
			}
		}

		return $deleted;
	}

	private function keyTableForRun(int $runId, ?int $typeId = null): string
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

		return SearchTableFactory::forType($typeId, 'key');
	}
}
