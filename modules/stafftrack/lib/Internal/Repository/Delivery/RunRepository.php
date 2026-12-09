<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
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

	/** Seconds an operation waits for the runs another operation holds. */
	private const LOCK_TIMEOUT = 5;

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
		$result = RunTable::add([
			'RUN_DATE' => $date,
			'AUTHOR_ID' => $authorId,
			'STATUS' => self::STATUS_DRAFT,
		]);
		$this->check($result, 'create the runs of ' . $authorId . ' on ' . $date->format('Y-m-d'));

		return (int)$result->getId();
	}

	/**
	 * Runs of every author from the date on, by date and then by identifier, each with the number of its stops
	 * and of the drivers they are given to, in one query.
	 *
	 * @return list<ListedRun>
	 */
	public function listFrom(Date $from): array
	{
		$rows = RunTable::query()
			->registerRuntimeField(
				new Reference('STOP', StopTable::class, Join::on('this.ID', 'ref.RUN_ID')),
			)
			->registerRuntimeField(new ExpressionField('STOP_COUNT', 'COUNT(%s)', 'STOP.ID'))
			->registerRuntimeField(new ExpressionField('DRIVER_COUNT', 'COUNT(DISTINCT %s)', 'STOP.DRIVER_ID'))
			->setSelect(['ID', 'RUN_DATE', 'AUTHOR_ID', 'STATUS', 'STOP_COUNT', 'DRIVER_COUNT'])
			->where('RUN_DATE', '>=', $from)
			->setOrder(['RUN_DATE' => 'ASC', 'ID' => 'ASC'])
			->fetchAll()
		;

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

	/**
	 * @throws PersistenceException
	 */
	public function setStatus(int $id, string $status): void
	{
		$this->check(RunTable::update($id, ['STATUS' => $status]), 'set the status of the runs ' . $id);
	}

	/**
	 * A named lock of one set of runs, taken by the operations that must not overlap on it: an issue and the removal
	 * of a stop. The lock belongs to the database rather than to the process, so it holds between the nodes a portal
	 * runs on.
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

	private function connection(): Connection
	{
		/** @var Connection $connection */
		$connection = Application::getConnection();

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
