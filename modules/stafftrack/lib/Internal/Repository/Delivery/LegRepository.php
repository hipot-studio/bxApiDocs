<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Query\Filter\ConditionTree;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\LegTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\WithTravelMode;

/**
 * The road geometry of the legs of the routes of the dates (PRD Р31): an encoded polyline by the date and the keys of
 * the places the leg goes from and to. A leg is named «from>to» ({@see legKey()}): a key of a place has no «>».
 *
 * The repository neither validates nor opens a transaction.
 */
class LegRepository
{
	use WithTravelMode;

	private const DATE_FORMAT = 'Y-m-d';
	private const SEPARATOR = '>';
	private const CHUNK = 500;
	private const READ_PAIRS = 128;
	private const WRITE_ROWS = 32;
	private const WRITE_POLYLINE_BYTES = 524288;
	private const LOCK_CONNECTION_NAME = 'stafftrack_delivery_legs_lock';

	public static function legKey(string $fromKey, string $toKey): string
	{
		return $fromKey . self::SEPARATOR . $toKey;
	}

	/**
	 * @param list<string> $legKeys
	 * @return array<string, string> the polyline by the key of the leg; a leg the date has none of is left out
	 */
	public function listByKeys(Date $date, array $legKeys): array
	{
		$wanted = [];
		foreach ($legKeys as $legKey)
		{
			if (str_contains($legKey, self::SEPARATOR))
			{
				$wanted[$legKey] = true;
			}
		}

		$polylines = [];
		foreach (array_chunk(array_keys($wanted), self::READ_PAIRS) as $chunk)
		{
			$byOrigin = [];
			foreach ($chunk as $legKey)
			{
				[$fromKey, $toKey] = $this->placesOf($legKey);
				$byOrigin[$fromKey][] = $toKey;
			}

			$pairs = Query::filter();
			$pairs->logic(ConditionTree::LOGIC_OR);
			foreach ($byOrigin as $fromKey => $toKeys)
			{
				$pairs->where(Query::filter()->where('FROM_KEY', (string)$fromKey)->whereIn('TO_KEY', $toKeys));
			}

			$rows = LegTable::query()
				->setSelect(['FROM_KEY', 'TO_KEY', 'POLYLINE'])
				->where('RUN_DATE', $date)
				->where('PROFILE', $this->mode)
				->where($pairs)
				->exec()
			;
			while ($row = $rows->fetch())
			{
				$legKey = self::legKey((string)$row['FROM_KEY'], (string)$row['TO_KEY']);
				// The database may compare place keys using a case-insensitive collation.
				if (isset($wanted[$legKey]))
				{
					$polylines[$legKey] = (string)$row['POLYLINE'];
				}
			}
		}

		return $polylines;
	}

	/**
	 * @param list<string> $legKeys
	 * @return array<string, string>
	 */
	public function listByKeysFromMaster(Date $date, array $legKeys): array
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->listByKeys($date, $legKeys);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function tryLock(Date $date): bool
	{
		return $this->lockConnection()->lock($this->lockName($date), 0);
	}

	public function unlock(Date $date): void
	{
		$this->lockConnection()->unlock($this->lockName($date));
	}

	private function lockName(Date $date): string
	{
		return 'stafftrack.delivery.legs.' . $date->format(self::DATE_FORMAT) . '.' . $this->mode;
	}

	private function lockConnection(): Connection
	{
		// MySQL 5.6 holds only one named lock per connection.
		$pool = Application::getInstance()->getConnectionPool();
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::LOCK_CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::LOCK_CONNECTION_NAME)
		;

		return $connection;
	}

	/**
	 * Keeps the legs of the date; a leg the date has already keeps the new polyline.
	 *
	 * @param array<string, string> $polylines by the key of the leg
	 */
	public function add(Date $date, array $polylines): void
	{
		// Concurrent routes may share legs in a different order. Acquire their unique keys in the same order.
		ksort($polylines, SORT_STRING);
		$created = new DateTime();
		$rows = [];
		$bytes = 0;
		foreach ($polylines as $legKey => $polyline)
		{
			$length = strlen($polyline);
			if ($rows !== [] && (count($rows) >= self::WRITE_ROWS || $bytes + $length > self::WRITE_POLYLINE_BYTES))
			{
				$this->mergeRows($rows);
				$rows = [];
				$bytes = 0;
			}

			[$fromKey, $toKey] = $this->placesOf($legKey);
			$rows[] = [
				'RUN_DATE' => $date,
				'PROFILE' => $this->mode,
				'FROM_KEY' => $fromKey,
				'TO_KEY' => $toKey,
				'POLYLINE' => $polyline,
				'DATE_CREATE' => $created,
			];
			$bytes += $length;
		}

		if ($rows !== [])
		{
			$this->mergeRows($rows);
		}
	}

	/**
	 * @param list<array> $rows
	 */
	private function mergeRows(array $rows): void
	{
		$connection = $this->connection();
		$connection->queryExecute($connection->getSqlHelper()->prepareMergeValues(
			LegTable::getTableName(),
			['RUN_DATE', 'PROFILE', 'FROM_KEY', 'TO_KEY'],
			$rows,
			['POLYLINE'],
		));
	}

	/**
	 * @return list<Date> the dates from the first one up to the second one, not including it, that have legs, ascending
	 */
	public function listDates(Date $from, Date $before): array
	{
		$rows = LegTable::query()
			->setSelect(['RUN_DATE'])
			->setDistinct()
			->where('RUN_DATE', '>=', $from)
			->where('RUN_DATE', '<', $before)
			->setOrder(['RUN_DATE' => 'ASC'])
			->fetchAll()
		;

		return $this->datesOf($rows);
	}

	public function lastId(): int
	{
		$row = LegTable::query()->setSelect(['ID'])->setOrder(['ID' => 'DESC'])->setLimit(1)->fetch();

		return (int)($row['ID'] ?? 0);
	}

	/**
	 * Checks only the dates encountered on a page of the bounded ID range. Cursor 0 starts the next sweep.
	 *
	 * @return array{dates: list<Date>, nextId: int}
	 */
	public function orphanDatePage(int $afterId, int $throughId, int $limit = 1000): array
	{
		$rows = LegTable::query()
			->setSelect(['ID', 'RUN_DATE'])
			->where('ID', '>', $afterId)
			->where('ID', '<=', $throughId)
			->setOrder(['ID' => 'ASC'])
			->setLimit($limit)
			->fetchAll()
		;
		if ($rows === [])
		{
			return ['dates' => [], 'nextId' => 0];
		}

		$dates = [];
		foreach ($this->datesOf($rows) as $date)
		{
			$dates[$date->format(self::DATE_FORMAT)] = $date;
		}

		$connection = $this->connection();
		$sql = $connection->getSqlHelper();
		foreach (array_chunk(array_values($dates), self::CHUNK) as $chunk)
		{
			$in = implode(', ', array_map(static fn (Date $date): string => $sql->convertToDbDate($date), $chunk));
			$usedDates = $connection->query(
				'SELECT DISTINCT R.RUN_DATE FROM ' . RunTable::getTableName() . ' R'
				. ' INNER JOIN ' . StopTable::getTableName() . ' S ON S.RUN_ID = R.ID'
				. ' WHERE R.AUTHOR_ID = ' . RunRepository::SHARED_AUTHOR_ID
				. ' AND R.RUN_DATE IN (' . $in . ')',
			)->fetchAll();

			foreach ($this->datesOf($usedDates) as $date)
			{
				unset($dates[$date->format(self::DATE_FORMAT)]);
			}
		}

		$lastId = (int)$rows[array_key_last($rows)]['ID'];

		return [
			'dates' => array_values($dates),
			'nextId' => count($rows) < $limit || $lastId === $throughId ? 0 : $lastId,
		];
	}

	/**
	 * @return int the legs deleted
	 */
	public function deleteByDate(Date $date): int
	{
		$connection = $this->connection();
		$connection->queryExecute(
			'DELETE FROM ' . LegTable::getTableName()
			. ' WHERE RUN_DATE = ' . $connection->getSqlHelper()->convertToDbDate($date),
		);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * @param array<string, true> $keptLegKeys the legs of the date to keep; none deletes every leg of the date
	 * @return int the legs deleted
	 */
	public function deleteExcept(Date $date, array $keptLegKeys): int
	{
		$rows = LegTable::query()
			->setSelect(['ID', 'FROM_KEY', 'TO_KEY'])
			->where('PROFILE', $this->mode)
			->where('RUN_DATE', $date)
			->fetchAll()
		;

		$ids = [];
		foreach ($rows as $row)
		{
			if (!isset($keptLegKeys[self::legKey((string)$row['FROM_KEY'], (string)$row['TO_KEY'])]))
			{
				$ids[] = (int)$row['ID'];
			}
		}

		$connection = $this->connection();
		foreach (array_chunk($ids, self::CHUNK) as $chunk)
		{
			$connection->queryExecute(
				'DELETE FROM ' . LegTable::getTableName() . ' WHERE ID IN (' . implode(', ', $chunk) . ')',
			);
		}

		return count($ids);
	}

	/**
	 * @param array<mixed> $rows
	 * @return list<Date>
	 */
	private function datesOf(array $rows): array
	{
		$dates = [];
		foreach ($rows as $row)
		{
			$value = is_array($row) ? ($row['RUN_DATE'] ?? null) : null;
			if ($value instanceof Date)
			{
				$dates[] = $value;
			}
			elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value))
			{
				$dates[] = new Date(substr($value, 0, 10), 'Y-m-d');
			}
		}

		return $dates;
	}

	/**
	 * @return array{string, string} the keys of the places the leg goes from and to
	 */
	private function placesOf(string $legKey): array
	{
		$parts = explode(self::SEPARATOR, $legKey, 2);

		return [$parts[0], $parts[1] ?? ''];
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
