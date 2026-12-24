<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\DuplicateEntryException;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\IssueTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\RunTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;

/**
 * Runs of the logists: one set per date and author, held by the unique key on the pair.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes.
 *
 * @phpstan-type StoredRun array{
 *     id: int,
 *     date: Date,
 *     authorId: int,
 *     status: string,
 *     issuedAt: DateTime|null,
 * }
 * @phpstan-type ListedRun array{
 *     id: int,
 *     date: Date,
 *     authorId: int,
 *     status: string,
 *     stopCount: int,
 *     driverCount: int,
 * }
 */
class RunRepository
{
	public const STATUS_DRAFT = 'draft';
	public const STATUS_ISSUED = 'issued';
	public const SHARED_AUTHOR_ID = 0;

	/** Seconds an operation waits for the runs another operation holds. */
	private const LOCK_TIMEOUT = 5;
	private const NESTED_LOCK_CONNECTION_NAME = 'stafftrack_delivery_run_lock';

	/**
	 * @return StoredRun|null
	 */
	public function find(Date $date, int $authorId): ?array
	{
		$row = RunTable::query()
			->setSelect(['ID', 'RUN_DATE', 'AUTHOR_ID', 'STATUS'])
			->where('RUN_DATE', $date)
			->where('AUTHOR_ID', $authorId)
			->fetch()
		;

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @return StoredRun|null `issuedAt` is the time of the latest issue of the runs
	 */
	public function get(int $id): ?array
	{
		$row = RunTable::query()
			->setSelect(['ID', 'RUN_DATE', 'AUTHOR_ID', 'STATUS'])
			->where('ID', $id)
			->fetch()
		;

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @return int identifier of the runs
	 * @throws PersistenceException
	 * @throws \Bitrix\Main\DB\SqlQueryException when the author already has runs on the date
	 */
	public function create(Date $date, int $authorId): int
	{
		if ($authorId !== self::SHARED_AUTHOR_ID)
		{
			return $this->insertRun($date, $authorId);
		}

		if (!$this->lockSharedDate($date))
		{
			throw new PersistenceException('The date of the shared runs is busy');
		}

		try
		{
			return $this->insertRun($date, $authorId);
		}
		finally
		{
			$this->unlockSharedDate($date);
		}
	}

	private function insertRun(Date $date, int $authorId): int
	{
		$result = RunTable::add([
			'RUN_DATE' => $date,
			'AUTHOR_ID' => $authorId,
			'STATUS' => self::STATUS_DRAFT,
		]);
		$this->check($result, 'create the runs of ' . $authorId . ' on ' . $date->format('Y-m-d'));

		return (int)$result->getId();
	}

	/**
	 * @return StoredRun|null
	 */
	public function findShared(Date $date): ?array
	{
		return $this->find($date, self::SHARED_AUTHOR_ID);
	}

	/** Returns null when another operation holds the date before its first shared run has been created. */
	public function findOrCreateShared(Date $date): ?int
	{
		$run = $this->findShared($date);
		if ($run !== null)
		{
			return $run['id'];
		}

		if (!$this->lockSharedDate($date))
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->findShared($date)['id'] ?? $this->insertRun($date, self::SHARED_AUTHOR_ID);
		}
		catch (DuplicateEntryException $exception)
		{
			// An older node can still create the shared run without holding the date lock.
			return $this->findShared($date)['id'] ?? throw $exception;
		}
		finally
		{
			$pool->useMasterOnly(false);
			$this->unlockSharedDate($date);
		}
	}

	/**
	 * @throws PersistenceException
	 * @throws SqlQueryException
	 */
	public function createShared(Date $date): int
	{
		return $this->create($date, self::SHARED_AUTHOR_ID);
	}

	/**
	 * Runs of every author from the date on, by date and then by identifier, each with the number of its stops
	 * and of the drivers they are given to, in one query.
	 *
	 * @return list<ListedRun>
	 */
	public function listFrom(Date $from): array
	{
		return $this->listRunsFrom($from, null);
	}

	/**
	 * @return list<ListedRun>
	 */
	public function listSharedFrom(Date $from, ?Date $to = null): array
	{
		return $this->listRunsFrom($from, self::SHARED_AUTHOR_ID, $to);
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, Date>
	 */
	public function datesByIds(array $runIds): array
	{
		$runIds = array_values(array_unique(array_map('intval', $runIds)));
		if ($runIds === [])
		{
			return [];
		}

		$rows = RunTable::query()
			->setSelect(['ID', 'RUN_DATE'])
			->whereIn('ID', $runIds)
			->fetchAll()
		;

		$dates = [];
		foreach ($rows as $row)
		{
			$dates[(int)$row['ID']] = $row['RUN_DATE'];
		}

		return $dates;
	}

	/**
	 * @param list<int> $runIds
	 * @return array<int, DateTime>
	 */
	public function lastIssuedAtByRuns(array $runIds): array
	{
		$runIds = array_values(array_unique(array_map('intval', $runIds)));
		if ($runIds === [])
		{
			return [];
		}

		$rows = IssueTable::query()
			->setSelect(['RUN_ID', 'ISSUED_AT'])
			->whereIn('RUN_ID', $runIds)
			->setOrder(['ISSUED_AT' => 'DESC', 'ID' => 'DESC'])
			->fetchAll()
		;

		$issuedAt = [];
		foreach ($rows as $row)
		{
			$runId = (int)$row['RUN_ID'];
			if (!isset($issuedAt[$runId]) && $row['ISSUED_AT'] instanceof DateTime)
			{
				$issuedAt[$runId] = $row['ISSUED_AT'];
			}
		}

		return $issuedAt;
	}

	/**
	 * @throws PersistenceException
	 */
	public function setStatus(int $id, string $status): void
	{
		$this->check(RunTable::update($id, ['STATUS' => $status]), 'set the status of the runs ' . $id);
	}

	/** Serializes creating the first shared run with writing a day off while the date has no run. */
	public function lockSharedDate(Date $date): bool
	{
		return $this->connection()->lock($this->sharedDateLockName($date), self::LOCK_TIMEOUT);
	}

	public function unlockSharedDate(Date $date): void
	{
		$this->connection()->unlock($this->sharedDateLockName($date));
	}

	private function sharedDateLockName(Date $date): string
	{
		return 'stafftrack.delivery.run.date.' . $date->format('Y-m-d');
	}

	/**
	 * A named lock of one set of runs, taken by the operations that must not overlap on it: the sync of the date (the
	 * opening, the sync of one visit and the one before an issue or a distribution; a stop that leaves for another
	 * date is moved under the lock of the runs of that date), the issue, the distribution, the drivers, the order and
	 * the pins of the stops (AssignDriver, MoveStop, PinStop, ReorderStops, UnassignDriver), the marks, the removal of
	 * a stop and the release of a visit, the edit of a visit (the runs of its stop, the shared runs of its date when
	 * it has none) and the deletion of a zone. An operation holds one lock at a time: MySQL 5.6 keeps one named lock
	 * per session.
	 *
	 * The lock keeps the stops of these runs from the operations of these runs only: a sync takes the stop of a visit
	 * moved to another date under the lock of the runs of that date. A stop is deleted under the lock only while it
	 * stays an unissued one of these runs ({@see StopRepository::deleteIf()}), and a visit is edited only while it
	 * stays on their date. The lock belongs to the database rather than to the process, so it holds between the nodes
	 * a portal runs on.
	 *
	 * @return bool false when another operation holds the runs longer than the wait allows
	 */
	public function lock(int $id): bool
	{
		return $this->connection()->lock($this->getLockName($id), self::LOCK_TIMEOUT);
	}

	public function unlock(int $id): void
	{
		$this->connection()->unlock($this->getLockName($id));
	}

	public function lockNested(int $id): bool
	{
		return $this->nestedLockConnection()->lock($this->getLockName($id), self::LOCK_TIMEOUT);
	}

	public function unlockNested(int $id): void
	{
		$this->nestedLockConnection()->unlock($this->getLockName($id));
	}

	/**
	 * @return list<ListedRun>
	 */
	private function listRunsFrom(Date $from, ?int $authorId, ?Date $to = null): array
	{
		$query = RunTable::query()
			->registerRuntimeField(
				new Reference('STOP', StopTable::class, Join::on('this.ID', 'ref.RUN_ID')),
			)
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(%s)', 'STOP.ID'))
			->registerRuntimeField(new ExpressionField('DRIVER_COUNT', 'COUNT(DISTINCT %s)', 'STOP.DRIVER_ID'))
			->setSelect(['ID', 'RUN_DATE', 'AUTHOR_ID', 'STATUS', 'STOP_COUNT', 'DRIVER_COUNT'])
			->where('RUN_DATE', '>=', $from)
			->setOrder(['RUN_DATE' => 'ASC', 'ID' => 'ASC'])
		;
		if ($authorId !== null)
		{
			$query->where('AUTHOR_ID', $authorId);
		}
		if ($to !== null)
		{
			$query->where('RUN_DATE', '<=', $to);
		}
		$rows = $query->fetchAll();

		$runs = [];
		foreach ($rows as $row)
		{
			$runs[] = [
				'id' => (int)$row['ID'],
				'date' => $row['RUN_DATE'],
				'authorId' => (int)$row['AUTHOR_ID'],
				'status' => (string)$row['STATUS'],
				'stopCount' => (int)$row['STOP_COUNT'],
				'driverCount' => (int)$row['DRIVER_COUNT'],
			];
		}

		return $runs;
	}

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

		return $connection;
	}

	private function nestedLockConnection(): Connection
	{
		$pool = Application::getInstance()->getConnectionPool();
		/** @var Connection $connection */
		$connection = $pool->getConnection(self::NESTED_LOCK_CONNECTION_NAME)
			?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::NESTED_LOCK_CONNECTION_NAME)
		;

		return $connection;
	}

	private function getLockName(int $id): string
	{
		return 'stafftrack.delivery.run.' . $id;
	}

	/**
	 * @return StoredRun
	 */
	private function present(array $row): array
	{
		$id = (int)$row['ID'];

		return [
			'id' => $id,
			'date' => $row['RUN_DATE'],
			'authorId' => (int)$row['AUTHOR_ID'],
			'status' => (string)$row['STATUS'],
			'issuedAt' => $this->lastIssuedAt($id),
		];
	}

	private function lastIssuedAt(int $runId): ?DateTime
	{
		$row = IssueTable::query()
			->setSelect(['ISSUED_AT'])
			->where('RUN_ID', $runId)
			->setOrder(['ISSUED_AT' => 'DESC', 'ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return is_array($row) && $row['ISSUED_AT'] instanceof DateTime ? $row['ISSUED_AT'] : null;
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
}
