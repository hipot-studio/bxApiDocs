<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Model\Delivery\OptimizationTable;

/**
 * The calculations of the order of the stops of a driver (PRD Д-17): the moment of the press the deadline counts from,
 * the stops of the driver as they were at it, the outcome and, once applied, the order before it and after it, the
 * stops as the order left them and the summary of the change. An outcome is written once, over a running
 * calculation only: whatever writes first is the outcome.
 *
 * The repository neither validates nor opens a transaction.
 *
 * @phpstan-type SortPlace array{id: int, sort: ?int, sortSource: ?string}
 * @phpstan-type Optimization array{
 *     id: int,
 *     date: Date,
 *     driverId: int,
 *     authorId: int,
 *     startedAt: int,
 *     status: string,
 *     fingerprint: string,
 *     prevOrder: list<SortPlace>|null,
 *     newOrder: list<int>|null,
 *     appliedFingerprint: ?string,
 *     summary: array<string, mixed>|null,
 * }
 */
class OptimizationRepository
{
	public const STATUS_QUEUED = 'queued';
	public const STATUS_RUNNING = 'running';
	public const STATUS_APPLIED = 'applied';
	public const STATUS_NO_BETTER = 'no_better';
	public const STATUS_FAILED = 'failed';
	public const STATUS_CHANGED = 'changed';
	public const STATUS_UNDONE = 'undone';

	/** Seconds a start waits for another one checking whether the portal is busy: the check takes a moment. */
	private const LOCK_TIMEOUT = 1;
	private const LOCK_NAME = 'stafftrack_delivery_optimization_start';

	/**
	 * @param int $startedAt the moment of the press, a timestamp
	 * @param string $fingerprint {@see StopRepository::driverFingerprint()} at the press
	 * @throws PersistenceException
	 */
	public function add(
		Date $date,
		int $driverId,
		int $authorId,
		int $startedAt,
		string $fingerprint,
		bool $queued = false,
	): int
	{
		$result = OptimizationTable::add([
			'RUN_DATE' => $date,
			'DRIVER_ID' => $driverId,
			'AUTHOR_ID' => $authorId,
			'STARTED_AT' => DateTime::createFromTimestamp($startedAt),
			'STATUS' => $queued ? self::STATUS_QUEUED : self::STATUS_RUNNING,
			'FINGERPRINT' => $fingerprint,
		]);
		$this->check($result, 'add a calculation of the order of a driver');

		return (int)$result->getId();
	}

	public function startQueued(int $id, int $startedAt): bool
	{
		return $this->updateIf($id, self::STATUS_QUEUED, [
			'STATUS' => self::STATUS_RUNNING,
			'STARTED_AT' => DateTime::createFromTimestamp($startedAt),
		]);
	}

	public function finishQueued(int $id, string $status): void
	{
		$this->updateIf($id, self::STATUS_QUEUED, ['STATUS' => $status]);
	}

	/**
	 * @return Optimization|null
	 */
	public function get(int $id): ?array
	{
		$row = OptimizationTable::getById($id)->fetch();

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @param list<int> $ids
	 * @return list<array{id: int, status: string, startedAt: int}>
	 */
	public function statusesForAuthor(array $ids, int $authorId): array
	{
		if ($ids === [])
		{
			return [];
		}

		$rows = OptimizationTable::query()
			->setSelect(['ID', 'STATUS', 'STARTED_AT'])
			->where('AUTHOR_ID', $authorId)
			->whereIn('ID', $ids)
			->fetchAll()
		;

		return array_values(array_map(
			static fn (array $row): array => [
				'id' => (int)$row['ID'],
				'status' => (string)$row['STATUS'],
				'startedAt' => $row['STARTED_AT']->getTimestamp(),
			],
			$rows,
		));
	}

	/**
	 * Whether a calculation of the portal started later than the moment is still running.
	 *
	 * @param int $since a timestamp
	 */
	public function hasRunningAfter(int $since): bool
	{
		$row = OptimizationTable::query()
			->setSelect(['ID'])
			->where('STATUS', self::STATUS_RUNNING)
			->where('STARTED_AT', '>', DateTime::createFromTimestamp($since))
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/**
	 * The last applied calculation of each driver of the date: the one «Вернуть прежний» undoes while the stops of
	 * the driver are as it left them.
	 *
	 * @return array<int, array{id: int, appliedFingerprint: string}> by driver id
	 */
	public function lastAppliedByDriver(Date $date): array
	{
		$rows = OptimizationTable::query()
			->setSelect(['ID', 'DRIVER_ID', 'APPLIED_FINGERPRINT'])
			->where('RUN_DATE', $date)
			->where('STATUS', self::STATUS_APPLIED)
			->setOrder(['ID' => 'ASC'])
			->fetchAll()
		;

		$applied = [];
		foreach ($rows as $row)
		{
			$applied[(int)$row['DRIVER_ID']] = [
				'id' => (int)$row['ID'],
				'appliedFingerprint' => (string)$row['APPLIED_FINGERPRINT'],
			];
		}

		return $applied;
	}

	/**
	 * Writes the outcome of a running calculation that changed nothing.
	 *
	 * @param string $status {@see self::STATUS_NO_BETTER}, {@see self::STATUS_FAILED} or
	 *     {@see self::STATUS_CHANGED}
	 * @return bool false when the calculation already has an outcome
	 */
	public function finish(int $id, string $status): bool
	{
		return $this->updateIf($id, self::STATUS_RUNNING, ['STATUS' => $status]);
	}

	/**
	 * Writes the applied order as the outcome of a running calculation.
	 *
	 * @param list<SortPlace> $prevOrder the places of the stops of the driver before it
	 * @param list<int> $newOrder the stops of the driver in the new order
	 * @param string $appliedFingerprint {@see StopRepository::driverFingerprint()} after it
	 * @param array<string, mixed> $summary
	 * @return bool false when the calculation already has an outcome
	 */
	public function apply(int $id, array $prevOrder, array $newOrder, string $appliedFingerprint, array $summary): bool
	{
		return $this->updateIf($id, self::STATUS_RUNNING, [
			'STATUS' => self::STATUS_APPLIED,
			'PREV_ORDER' => Json::encode($prevOrder),
			'NEW_ORDER' => Json::encode($newOrder),
			'APPLIED_FINGERPRINT' => $appliedFingerprint,
			'SUMMARY' => Json::encode($summary),
		]);
	}

	/**
	 * @return bool false when the calculation is not applied
	 */
	public function undo(int $id): bool
	{
		return $this->updateIf($id, self::STATUS_APPLIED, ['STATUS' => self::STATUS_UNDONE]);
	}

	/**
	 * @return int the calculations of the dates before the given one deleted
	 */
	public function deleteBefore(Date $date): int
	{
		$connection = $this->connection();
		$connection->queryExecute(
			'DELETE FROM ' . OptimizationTable::getTableName()
			. ' WHERE RUN_DATE < ' . $connection->getSqlHelper()->convertToDbDate($date),
		);

		return $connection->getAffectedRowsCount();
	}

	/**
	 * A named lock of the starts of the portal: the check that no calculation is running and the addition of a new one
	 * go under it. It belongs to the database, so it holds between the nodes of a portal. A start holds no other
	 * named lock.
	 *
	 * @return bool false when another start holds it longer than the wait allows
	 */
	public function lockStart(): bool
	{
		return $this->connection()->lock(self::LOCK_NAME, self::LOCK_TIMEOUT);
	}

	public function unlockStart(): void
	{
		$this->connection()->unlock(self::LOCK_NAME);
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function updateIf(int $id, string $status, array $fields): bool
	{
		$connection = $this->connection();
		$helper = $connection->getSqlHelper();
		$tableName = OptimizationTable::getTableName();
		[$set] = $helper->prepareUpdate($tableName, $fields);

		$connection->queryExecute(
			'UPDATE ' . $tableName . ' SET ' . $set
			. ' WHERE ID = ' . $id . ' AND STATUS = ' . $helper->convertToDbString($status),
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return Optimization
	 */
	private function present(array $row): array
	{
		$startedAt = $row['STARTED_AT'];

		return [
			'id' => (int)$row['ID'],
			'date' => $row['RUN_DATE'],
			'driverId' => (int)$row['DRIVER_ID'],
			'authorId' => (int)$row['AUTHOR_ID'],
			'startedAt' => $startedAt instanceof DateTime ? $startedAt->getTimestamp() : 0,
			'status' => (string)$row['STATUS'],
			'fingerprint' => (string)$row['FINGERPRINT'],
			'prevOrder' => $this->prevOrderOf($row['PREV_ORDER'] ?? null),
			'newOrder' => $this->newOrderOf($row['NEW_ORDER'] ?? null),
			'appliedFingerprint' => $row['APPLIED_FINGERPRINT'] === null ? null : (string)$row['APPLIED_FINGERPRINT'],
			'summary' => $this->summaryOf($row['SUMMARY'] ?? null),
		];
	}

	/**
	 * @return list<array{id: int, sort: ?int, sortSource: ?string}>|null
	 */
	private function prevOrderOf(mixed $value): ?array
	{
		$items = $this->decode($value);
		if ($items === null)
		{
			return null;
		}

		$places = [];
		foreach ($items as $item)
		{
			if (is_array($item) && is_int($item['id'] ?? null))
			{
				$places[] = [
					'id' => $item['id'],
					'sort' => is_int($item['sort'] ?? null) ? $item['sort'] : null,
					'sortSource' => is_string($item['sortSource'] ?? null) ? $item['sortSource'] : null,
				];
			}
		}

		return $places;
	}

	/**
	 * @return list<int>|null
	 */
	private function newOrderOf(mixed $value): ?array
	{
		$items = $this->decode($value);

		return $items === null ? null : array_values(array_filter($items, 'is_int'));
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function summaryOf(mixed $value): ?array
	{
		/** @var array<string, mixed>|null $summary written by {@see self::apply()} */
		$summary = $this->decode($value);

		return $summary;
	}

	/**
	 * @return array<mixed>|null
	 */
	private function decode(mixed $value): ?array
	{
		if (!is_string($value) || $value === '')
		{
			return null;
		}

		try
		{
			$decoded = Json::decode($value);
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($decoded) ? $decoded : null;
	}

	/**
	 * @throws PersistenceException
	 */
	private function check(Result $result, string $action): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot ' . $action . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}
}
