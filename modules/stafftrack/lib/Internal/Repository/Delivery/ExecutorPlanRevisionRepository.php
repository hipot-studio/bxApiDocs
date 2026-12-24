<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorPlanRevisionTable;

/**
 * @phpstan-type Snapshot array{date: string, revision: int, count: int, effectId: int}
 * @phpstan-type Locked array{id: int, revision: int, digest: ?string, count: int, effectId: ?int}
 */
final class ExecutorPlanRevisionRepository
{
	/**
	 * @param list<int> $actorIds
	 * @return array<int, Locked>
	 */
	public function lockMany(array $actorIds, Date $date, DateTime $now): array
	{
		sort($actorIds, SORT_NUMERIC);
		$connection = ExecutorPlanRevisionTable::getEntity()->getConnection();
		$locked = [];
		foreach (array_chunk($actorIds, 250) as $batch)
		{
			$rows = array_map(static fn (int $actorId): array => [
				'ACTOR_ID' => $actorId,
				'PLAN_DATE' => $date,
				'REVISION' => 0,
				'POINT_COUNT' => 0,
				'SCANNED_AT' => $now,
			], $batch);
			$merge = $connection->getSqlHelper()->prepareMergeValues(
				ExecutorPlanRevisionTable::getTableName(),
				['ACTOR_ID', 'PLAN_DATE'],
				$rows,
				['SCANNED_AT'],
			);
			$connection->queryExecute($merge);
			$query = ExecutorPlanRevisionTable::query()
				->setSelect(['ID', 'ACTOR_ID', 'REVISION', 'DIGEST', 'POINT_COUNT', 'EFFECT_ID'])
				->whereIn('ACTOR_ID', $batch)
				->where('PLAN_DATE', $date)
				->setOrder(['ACTOR_ID' => 'ASC'])
			;
			$result = $connection->query($query->getQuery() . ' FOR UPDATE');
			while ($row = $result->fetch())
			{
				$locked[(int)$row['ACTOR_ID']] = [
					'id' => (int)$row['ID'],
					'revision' => (int)$row['REVISION'],
					'digest' => $row['DIGEST'] === null ? null : (string)$row['DIGEST'],
					'count' => (int)$row['POINT_COUNT'],
					'effectId' => $row['EFFECT_ID'] === null ? null : (int)$row['EFFECT_ID'],
				];
			}
		}
		if (count($locked) !== count($actorIds))
		{
			throw new PersistenceException('Cannot lock executor plan revisions');
		}

		return $locked;
	}

	/** @param array<int, array{revision: int, digest: string, count: int, effectId: int}> $revisions */
	public function saveMany(array $revisions): void
	{
		$connection = ExecutorPlanRevisionTable::getEntity()->getConnection();
		$helper = $connection->getSqlHelper();
		$table = ExecutorPlanRevisionTable::getTableName();
		foreach (array_chunk($revisions, 250, true) as $batch)
		{
			$fields = [];
			foreach (['REVISION' => 'revision', 'DIGEST' => 'digest', 'POINT_COUNT' => 'count', 'EFFECT_ID' => 'effectId']
				as $field => $key)
			{
				$case = 'CASE ' . $helper->quote('ID');
				foreach ($batch as $id => $revision)
				{
					$value = $revision[$key];
					$case .= ' WHEN ' . $id . ' THEN ' . (is_int($value) ? $value : $helper->convertToDbString($value));
				}
				$fields[$field] = new SqlExpression($case . ' END');
			}

			[$set] = $helper->prepareUpdate($table, $fields);
			$connection->queryExecute('UPDATE ' . $table . ' SET ' . $set . ' WHERE ID IN ('
				. implode(', ', array_keys($batch)) . ')');
		}
	}

	/** @param list<int> $ids */
	public function discardUnpublished(array $ids): void
	{
		$connection = ExecutorPlanRevisionTable::getEntity()->getConnection();
		foreach (array_chunk($ids, 250) as $batch)
		{
			$connection->queryExecute('DELETE FROM ' . ExecutorPlanRevisionTable::getTableName()
				. ' WHERE REVISION = 0 AND ID IN (' . implode(', ', $batch) . ')');
		}
	}

	/** @return Snapshot|null */
	public function current(int $actorId, Date $date): ?array
	{
		$row = $this->select($actorId, $date)->fetch();
		if (!is_array($row) || $row['EFFECT_ID'] === null)
		{
			return null;
		}

		return [
			'date' => $date->format('Y-m-d'),
			'revision' => (int)$row['REVISION'],
			'count' => (int)$row['POINT_COUNT'],
			'effectId' => (int)$row['EFFECT_ID'],
		];
	}

	/** @param list<int> $ids */
	public function markScanned(array $ids, DateTime $at): void
	{
		if ($ids === [])
		{
			return;
		}

		$connection = ExecutorPlanRevisionTable::getEntity()->getConnection();
		$helper = $connection->getSqlHelper();
		$table = ExecutorPlanRevisionTable::getTableName();
		[$set] = $helper->prepareUpdate($table, ['SCANNED_AT' => $at]);
		$connection->queryExecute(
			'UPDATE ' . $table . ' SET ' . $set . ' WHERE ID IN (' . implode(', ', $ids) . ')'
			. ' AND SCANNED_AT < ' . $helper->convertToDbDateTime($at),
		);
	}

	/**
	 * @param list<Date> $dates
	 * @return iterable<array{id: int, actorId: int, date: Date}>
	 */
	public function tracked(Date $from, array $dates = [], int $limit = 0, ?DateTime $dueBefore = null): iterable
	{
		$query = ExecutorPlanRevisionTable::query()
			->setSelect(['ID', 'ACTOR_ID', 'PLAN_DATE'])
			->where('PLAN_DATE', '>=', $from)
			->whereNotNull('EFFECT_ID')
			->setOrder(['SCANNED_AT' => 'ASC', 'ID' => 'ASC'])
		;
		if ($dates !== [])
		{
			$query->whereIn('PLAN_DATE', $dates);
		}
		if ($dueBefore !== null)
		{
			$query->where('SCANNED_AT', '<=', $dueBefore);
		}
		if ($limit > 0)
		{
			$query->setLimit($limit);
		}

		foreach ($query->fetchAll() as $row)
		{
			yield ['id' => (int)$row['ID'], 'actorId' => (int)$row['ACTOR_ID'], 'date' => $row['PLAN_DATE']];
		}
	}

	private function select(int $actorId, Date $date): \Bitrix\Main\ORM\Query\Query
	{
		return ExecutorPlanRevisionTable::query()
			->setSelect(['ID', 'REVISION', 'DIGEST', 'POINT_COUNT', 'EFFECT_ID'])
			->where('ACTOR_ID', $actorId)
			->where('PLAN_DATE', $date)
		;
	}
}
