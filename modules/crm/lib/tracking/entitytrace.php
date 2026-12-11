<?php

namespace Bitrix\Crm\Tracking;

use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\DateTime;

/**
 * The actual trace of an entity: the one the details card shows the source of.
 *
 * Among the traces of the entity, newest first by DATE_CREATE and then by ID, the five newest are looked at
 * (the limit of the card) and the first one without a source or with an active source wins.
 * A trace without DATE_CREATE is the oldest one on every database.
 */
final class EntityTrace
{
	/** How many of the newest traces of an entity are looked at, the same as the details card. */
	private const LOOKUP_LIMIT = 5;

	private const CHUNK_SIZE = 500;

	/**
	 * @return array{ID: int, SOURCE_ID: int, DATE_CREATE: DateTime}|null
	 */
	public static function getActualTrace(int $entityTypeId, int $entityId): ?array
	{
		if ($entityTypeId <= 0 || $entityId <= 0)
		{
			return null;
		}

		return self::pickActual(self::getNewestTraces($entityTypeId, $entityId), self::getActualSourceIds());
	}

	/**
	 * The source of the actual trace of the entity.
	 *
	 * @return int|null Null for an entity without an actual trace or with an actual trace without a source.
	 */
	public static function getActualSourceId(int $entityTypeId, int $entityId): ?int
	{
		$sourceId = (int)(self::getActualTrace($entityTypeId, $entityId)['SOURCE_ID'] ?? 0);

		return $sourceId > 0 ? $sourceId : null;
	}

	/**
	 * @param int[] $entityIds
	 * @return array<int, int> Entity ID => trace ID; entities without an actual trace are absent.
	 */
	public static function getActualTraceIds(int $entityTypeId, array $entityIds): array
	{
		$entityIds = array_values(array_unique(array_filter(
			array_map(static fn($id): int => (int)$id, $entityIds),
			static fn(int $id): bool => $id > 0,
		)));
		if ($entityTypeId <= 0 || empty($entityIds))
		{
			return [];
		}

		$actualSourceIds = self::getActualSourceIds();
		$result = [];
		foreach (array_chunk($entityIds, self::CHUNK_SIZE) as $chunk)
		{
			$rows = Internals\TraceEntityTable::getList([
				'select' => [
					'ENTITY_ID',
					'TRACE_ID',
					'TRACE_SOURCE_ID' => 'TRACE.SOURCE_ID',
					'TRACE_DATE_CREATE' => 'TRACE.DATE_CREATE',
				],
				'filter' => [
					'=ENTITY_TYPE_ID' => $entityTypeId,
					'@ENTITY_ID' => $chunk,
					'!=TRACE.ID' => null,
				],
				'order' => ['ENTITY_ID' => 'ASC'] + self::getNewestFirstOrder('TRACE.DATE_CREATE', 'TRACE_ID'),
				'runtime' => [self::getDateCreateIsNullField('TRACE.DATE_CREATE')],
			]);

			$tracesByEntity = [];
			while ($row = $rows->fetch())
			{
				$entityId = (int)$row['ENTITY_ID'];
				if (count($tracesByEntity[$entityId] ?? []) >= self::LOOKUP_LIMIT)
				{
					continue;
				}

				$tracesByEntity[$entityId][] = [
					'ID' => $row['TRACE_ID'],
					'SOURCE_ID' => $row['TRACE_SOURCE_ID'],
					'DATE_CREATE' => $row['TRACE_DATE_CREATE'],
				];
			}

			foreach ($tracesByEntity as $entityId => $traces)
			{
				$trace = self::pickActual($traces, $actualSourceIds);
				if ($trace !== null)
				{
					$result[$entityId] = $trace['ID'];
				}
			}
		}

		return $result;
	}

	/**
	 * The trace a write of the source goes to: the actual trace, without it the newest of the traces looked at
	 * (their sources are archived), so that an archived source does not come back on unarchiving.
	 *
	 * @return array{ID: int, SOURCE_ID: int, DATE_CREATE: DateTime|null}|null Null for an entity without traces.
	 */
	public static function getWriteTarget(int $entityTypeId, int $entityId): ?array
	{
		if ($entityTypeId <= 0 || $entityId <= 0)
		{
			return null;
		}

		$traces = self::getNewestTraces($entityTypeId, $entityId);
		if (empty($traces))
		{
			return null;
		}

		return self::pickActual($traces, self::getActualSourceIds()) ?? self::normalizeTrace($traces[0]);
	}

	/**
	 * The traces the tracking block of the details card shows: the newest ones looked at, without the ones of an
	 * archived source.
	 *
	 * @return int[] Trace IDs, newest first; empty for an entity without traces.
	 */
	public static function getShownTraceIds(int $entityTypeId, int $entityId): array
	{
		if ($entityTypeId <= 0 || $entityId <= 0)
		{
			return [];
		}

		$actualSourceIds = self::getActualSourceIds();
		$ids = [];
		foreach (self::getNewestTraces($entityTypeId, $entityId) as $trace)
		{
			if (self::isShown($trace, $actualSourceIds))
			{
				$ids[] = (int)$trace['ID'];
			}
		}

		return $ids;
	}

	/**
	 * Writes the source into the write target of the entity in place, as the details card does: a target shared
	 * with other entities changes for all of them. Without traces a new one is created and bound for a source,
	 * and a clear does nothing. The caller checks that the source is active.
	 *
	 * @param int|null $sourceId Null clears the source.
	 * @param bool $isNew A new entity: a trace a channel bound to it on creation is kept as it is.
	 */
	public static function setSource(int $entityTypeId, int $entityId, ?int $sourceId, bool $isNew = false): void
	{
		if ($entityTypeId <= 0 || $entityId <= 0)
		{
			return;
		}

		$sourceId = $sourceId > 0 ? $sourceId : null;
		$target = self::getWriteTarget($entityTypeId, $entityId);
		if ($target === null)
		{
			if ($sourceId !== null)
			{
				$traceId = (int)Trace::create()->setSource($sourceId)->save();
				if ($traceId > 0)
				{
					Trace::appendEntity($traceId, $entityTypeId, $entityId);
				}
			}

			return;
		}

		if ($isNew || $target['SOURCE_ID'] === (int)$sourceId)
		{
			return;
		}

		Internals\TraceTable::update($target['ID'], ['SOURCE_ID' => $sourceId]);
	}

	/**
	 * Gives a new entity the source of the actual trace of the entity it is copied from, as the details card does
	 * on copying: the new entity gets a trace of its own, so a later change of its source keeps the origin.
	 * An origin without an active source gives nothing.
	 */
	public static function copySourceToNew(int $entityTypeId, int $sourceEntityId, int $targetEntityId): void
	{
		$sourceId = self::getActualSourceId($entityTypeId, $sourceEntityId);
		if ($sourceId > 0)
		{
			self::setSource($entityTypeId, $targetEntityId, $sourceId, isNew: true);
		}
	}

	/**
	 * @param array[] $traces Sorted newest first.
	 * @param array<int, true> $actualSourceIds
	 */
	private static function pickActual(array $traces, array $actualSourceIds): ?array
	{
		foreach ($traces as $trace)
		{
			if (self::isShown($trace, $actualSourceIds))
			{
				return self::normalizeTrace($trace);
			}
		}

		return null;
	}

	/**
	 * A trace without a source or with an active source: the card shows it.
	 *
	 * @param array<int, true> $actualSourceIds
	 */
	private static function isShown(array $trace, array $actualSourceIds): bool
	{
		$sourceId = (int)$trace['SOURCE_ID'];

		return $sourceId === 0 || isset($actualSourceIds[$sourceId]);
	}

	/**
	 * @return array{ID: int, SOURCE_ID: int, DATE_CREATE: DateTime|null}
	 */
	private static function normalizeTrace(array $trace): array
	{
		return [
			'ID' => (int)$trace['ID'],
			'SOURCE_ID' => (int)$trace['SOURCE_ID'],
			'DATE_CREATE' => $trace['DATE_CREATE'],
		];
	}

	/**
	 * @return array[] The newest traces of the entity, newest first.
	 */
	private static function getNewestTraces(int $entityTypeId, int $entityId): array
	{
		return Internals\TraceTable::getList([
			'select' => ['ID', 'SOURCE_ID', 'DATE_CREATE'],
			'filter' => [
				'=ENTITY.ENTITY_TYPE_ID' => $entityTypeId,
				'=ENTITY.ENTITY_ID' => $entityId,
			],
			'order' => self::getNewestFirstOrder('DATE_CREATE', 'ID'),
			'runtime' => [self::getDateCreateIsNullField('DATE_CREATE')],
			'limit' => self::LOOKUP_LIMIT,
		])->fetchAll();
	}

	/**
	 * Newest first, a trace without a date last: PostgreSQL would put NULL first in a descending order.
	 * Goes with getDateCreateIsNullField() in the runtime of the query.
	 *
	 * @return array<string, string>
	 */
	private static function getNewestFirstOrder(string $dateCreateField, string $traceIdField): array
	{
		return [
			'DATE_CREATE_IS_NULL' => 'ASC',
			$dateCreateField => 'DESC',
			$traceIdField => 'DESC',
		];
	}

	private static function getDateCreateIsNullField(string $dateCreateField): ExpressionField
	{
		return new ExpressionField('DATE_CREATE_IS_NULL', 'CASE WHEN %s IS NULL THEN 1 ELSE 0 END', $dateCreateField);
	}

	/**
	 * @return array<int, true>
	 */
	private static function getActualSourceIds(): array
	{
		$ids = [];
		foreach (Provider::getActualSources() as $source)
		{
			if (!empty($source['ID']))
			{
				$ids[(int)$source['ID']] = true;
			}
		}

		return $ids;
	}
}
