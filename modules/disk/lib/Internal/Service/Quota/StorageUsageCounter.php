<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use Bitrix\Disk\Driver;
use Bitrix\Disk\Internal\Entity\UserQuota;
use Bitrix\Disk\Internal\Enum\UsageStatus;
use Bitrix\Disk\Internal\Repository\Interface\UserQuotaRecalculationRepositoryInterface;
use Bitrix\Disk\Internal\Repository\Interface\UserQuotaRepositoryInterface;
use Bitrix\Disk\Internal\Service\Logger\LoggerFactory;
use Bitrix\Disk\Internals\StorageTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Disk\ProxyType;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Throwable;

/**
 * Used size of the personal storage of an employee: the stored counter, the deltas that move it and
 * the synchronous aggregation over the source of truth.
 *
 * An employee without a quota row is not counted at all - the counter is kept only for those a quota
 * is assigned to, so every operation over such an employee is a no-op.
 *
 * Accounting never costs the file operation it follows. The writing side - the delta, the mark and
 * the closing of a scope - carries its failures into the journal of the portal and leaves the row to
 * the recalculation queue instead of throwing them at the operation that has already written the
 * file. The side that judges a write answers as it always has: a question that cannot be answered
 * must not be taken for a yes.
 *
 * The service is stateful: it holds the quota rows read within the request and the scope of what an
 * operation has accumulated, so it is used as a singleton of the service locator.
 */
class StorageUsageCounter
{
	/** The journal the failures of the accounting are written into. */
	protected const LOG_FEATURE = 'disk personal quota accounting';

	/** Employees one grouped aggregation is allowed to sum over at once. */
	public const MAX_GROUPED_AGGREGATION = 100;

	/** @var array<int, UserQuota|null> */
	private array $rows = [];

	/** @var array<int, int> */
	private array $accumulatedDeltas = [];

	/** @var array<int, bool> Employees an open scope owes a mark for, by their id. */
	private array $deferredMarks = [];

	private int $accumulatorDepth = 0;

	/** @var array<int, int>|null Sizes a section without aggregation answers by, null outside one. */
	private ?array $sizesWithoutAggregation = null;

	public function __construct(
		private readonly UserQuotaRepositoryInterface $repository,
		private readonly UserQuotaRecalculationRepositoryInterface $recalculationRepository,
	)
	{
	}

	/**
	 * Returns the quota row of the employee - the last known used size together with the actuality
	 * status of it - or null when no quota is assigned to them.
	 */
	public function getUsage(int $userId): ?UserQuota
	{
		if (!array_key_exists($userId, $this->rows))
		{
			$this->rows[$userId] = $this->repository->findByUserId($userId);
		}

		return $this->rows[$userId];
	}

	/**
	 * Drops what the counter keeps about the employee: their row changed past the counter, so the
	 * next question about it is answered by the database.
	 */
	public function forget(int $userId): void
	{
		unset($this->rows[$userId]);
	}

	/**
	 * Moves the counter of the employee by $deltaBytes. While an accumulator scope is open the delta
	 * is summed in memory instead and reaches the database on the closing of the scope.
	 */
	public function applyDelta(int $userId, int $deltaBytes): void
	{
		try
		{
			if ($deltaBytes === 0 || $this->getUsage($userId) === null)
			{
				return;
			}

			if ($this->accumulatorDepth > 0)
			{
				$this->accumulatedDeltas[$userId] = ($this->accumulatedDeltas[$userId] ?? 0) + $deltaBytes;

				return;
			}

			$this->writeDelta($userId, $deltaBytes);
		}
		catch (Throwable $exception)
		{
			$this->handleAccountingFailure($userId, $deltaBytes, $exception);
		}
	}

	/**
	 * Aggregates the used size over the source of truth right now and writes it back by the very
	 * protocol the recalculation queue works the rows off with: the row is claimed first, and the
	 * claim is let go with the aggregated size. Returns the aggregated size, or null for an employee
	 * without a quota.
	 *
	 * The claim is what makes the write safe. A delta applied between the aggregation and the write
	 * lands on a row somebody holds, so it marks that row for one more pass instead of being buried
	 * by a size that never counted it. A row is claimed whatever state it was read in: one left
	 * behind by a count that broke is finished by the first write check that comes along, and a row
	 * a live run holds is protected by the claim itself - it only goes through if nobody has moved
	 * the row since it was read.
	 */
	public function computeNow(int $userId): ?int
	{
		$quota = $this->getUsage($userId);
		if ($quota === null)
		{
			return null;
		}

		if ($this->sizesWithoutAggregation !== null)
		{
			$size = $this->sizesWithoutAggregation[$userId] ?? throw new UsageNotReadyException($userId);
			$this->rows[$userId] = (clone $quota)->setUsedSize($size);

			return $size;
		}

		$claim = $this->recalculationRepository->capture($quota);

		$size = $this->aggregateVersionsSize($userId);

		if ($claim !== null)
		{
			$this->recalculationRepository->finishRecalculation($claim, $size);
		}

		// The size is kept whether or not the row took it: a claim refused belongs to somebody else,
		// and a counter that forgot the size would answer the next question of the very same request
		// by one more aggregation over the whole personal storage.
		$this->rows[$userId] = (clone $quota)->setUsedSize($size);

		return $size;
	}

	/**
	 * Runs a section that must not walk a personal storage - one holding a lock the walk would keep
	 * for its whole length. The quota rows are read anew on the way in, so the section judges by the
	 * quota as it stands now; a size that was never counted is answered by $countedSizes, the sizes
	 * counted right before the section, and without one there the question throws
	 * UsageNotReadyException instead of claiming the row and aggregating under the lock.
	 *
	 * @param callable $section The section; its result is returned.
	 * @param array<int, int> $countedSizes Used sizes by the id of the employee, counted before the section.
	 * @return mixed
	 * @throws UsageNotReadyException
	 */
	public function runWithoutAggregation(callable $section, array $countedSizes): mixed
	{
		$previous = $this->sizesWithoutAggregation;
		// A nested section keeps what the outer one was handed.
		$this->sizesWithoutAggregation = $countedSizes + ($previous ?? []);
		$this->rows = [];

		try
		{
			return $section();
		}
		finally
		{
			$this->sizesWithoutAggregation = $previous;
		}
	}

	/**
	 * The count a background caller makes over a row waiting in the recalculation queue: the row is
	 * claimed and summed by the protocol of computeNow(), and only then. Returns the aggregated size,
	 * or null when nothing was summed.
	 *
	 * Nobody waits for the answer here, so the storage is not summed for a row this call does not
	 * hold: a row a run has claimed is that run's to finish, a row already counted needs no count, and
	 * a claim refused belongs to somebody else. Such a row is not even asked for - a claim over a live
	 * one would take it away from the run holding it, which would then have summed for nothing.
	 */
	public function computeIfQueued(int $userId): ?int
	{
		$quota = $this->getUsage($userId);
		if ($quota === null || $quota->getUsedSizeStatus() !== UsageStatus::Stale)
		{
			return null;
		}

		$claim = $this->recalculationRepository->capture($quota);
		if ($claim === null)
		{
			return null;
		}

		$size = $this->aggregateVersionsSize($userId);
		$this->recalculationRepository->finishRecalculation($claim, $size);
		$this->rows[$userId] = (clone $quota)->setUsedSize($size);

		return $size;
	}

	/**
	 * Sums the sizes of the version rows of the personal storage subtree - the source of truth both
	 * this counter and the recalculation run answer by.
	 */
	public function aggregateVersionsSize(int $userId): int
	{
		$rootFolder = Driver::getInstance()->getStorageByUserId($userId)?->getRootObject();

		return $rootFolder === null ? 0 : (int)$rootFolder->countSizeOfVersions();
	}

	/**
	 * Sums the version rows of the personal storages of several employees in one grouped query over
	 * the same source of truth as aggregateVersionsSize(). An employee without a personal storage
	 * spends nothing. The query walks the whole subtree of every storage, so the batch is bounded.
	 *
	 * @param int[] $userIds No more than self::MAX_GROUPED_AGGREGATION employees.
	 * @return array<int, int> Size in bytes by the id of the employee, for every employee asked about.
	 * @throws ArgumentException
	 */
	public function aggregateVersionsSizes(array $userIds): array
	{
		$userIds = array_values(array_unique(array_map('intval', $userIds)));
		if (count($userIds) > self::MAX_GROUPED_AGGREGATION)
		{
			throw new ArgumentException(
				'No more than ' . self::MAX_GROUPED_AGGREGATION . ' employees are aggregated at once',
				'userIds',
			);
		}

		$sizes = array_fill_keys($userIds, 0);
		if ($userIds === [])
		{
			return $sizes;
		}

		$ownerByRoot = [];
		$storages = StorageTable::query()
			->setSelect(['ENTITY_ID', 'ROOT_OBJECT_ID'])
			->where('MODULE_ID', Driver::INTERNAL_MODULE_ID)
			->where('ENTITY_TYPE', ProxyType\User::class)
			->whereIn('ENTITY_ID', array_map('strval', $userIds))
			->fetchAll()
		;
		foreach ($storages as $storage)
		{
			$rootId = (int)$storage['ROOT_OBJECT_ID'];
			if ($rootId > 0)
			{
				$ownerByRoot[$rootId] = (int)$storage['ENTITY_ID'];
			}
		}

		if ($ownerByRoot === [])
		{
			return $sizes;
		}

		$rows = VersionTable::query()
			->registerRuntimeField(new ExpressionField('TOTAL_SIZE', 'SUM(%s)', ['SIZE']))
			->setSelect(['ROOT_ID' => 'PATH_CHILD.PARENT_ID', 'TOTAL_SIZE'])
			->whereIn('PATH_CHILD.PARENT_ID', array_keys($ownerByRoot))
			->setGroup(['PATH_CHILD.PARENT_ID'])
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$userId = $ownerByRoot[(int)$row['ROOT_ID']] ?? null;
			if ($userId !== null)
			{
				$sizes[$userId] = (int)$row['TOTAL_SIZE'];
			}
		}

		return $sizes;
	}

	/**
	 * Puts the counter of the employee into the recalculation queue. While an accumulator scope is
	 * open the mark waits for the deltas of that scope and reaches the database right after them.
	 */
	public function invalidate(int $userId): void
	{
		try
		{
			if ($this->getUsage($userId) === null)
			{
				return;
			}

			if ($this->accumulatorDepth > 0)
			{
				$this->deferredMarks[$userId] = true;

				return;
			}

			$this->markForRecalculation($userId);
		}
		catch (Throwable $exception)
		{
			$this->handleAccountingFailure($userId, 0, $exception);
		}
	}

	/**
	 * Opens a scope where deltas are summed per employee instead of reaching the database one by one.
	 * The caller closes the scope even when the operation fails, otherwise what it summed is lost.
	 */
	public function openAccumulator(): void
	{
		$this->accumulatorDepth++;
	}

	/**
	 * Closes the scope opened by openAccumulator() and writes one update per employee, then the marks
	 * the scope owes. Scopes nest: both reach the database on the closing of the outermost one.
	 */
	public function flushAccumulator(): void
	{
		if ($this->accumulatorDepth === 0)
		{
			return;
		}

		$this->accumulatorDepth--;

		if ($this->accumulatorDepth > 0)
		{
			return;
		}

		$deltas = $this->accumulatedDeltas;
		$this->accumulatedDeltas = [];

		$markedEmployees = array_keys($this->deferredMarks);
		$this->deferredMarks = [];

		// One employee the accounting broke on does not cost the rest of the scope its writes: what
		// was summed for the others is theirs, and the marks are owed all the same.
		foreach ($deltas as $userId => $deltaBytes)
		{
			try
			{
				$this->writeDelta($userId, $deltaBytes);
			}
			catch (Throwable $exception)
			{
				$this->handleAccountingFailure($userId, $deltaBytes, $exception);
			}
		}

		// The marks go after the deltas and not before them: a row marked first and moved by a delta
		// afterwards can be recalculated in between, and the delta then lands on an aggregate that
		// already counts it - understating what the employee has spent until the drift is verified.
		foreach ($markedEmployees as $userId)
		{
			try
			{
				$this->markForRecalculation($userId);
			}
			catch (Throwable $exception)
			{
				$this->handleAccountingFailure($userId, 0, $exception);
			}
		}
	}

	/**
	 * What is done with an accounting that broke: the reason goes into the journal of the portal, the
	 * row is left to the recalculation queue as far as that is still possible, and what the counter
	 * kept about the employee is dropped - it stands for a write that may or may not have landed.
	 */
	private function handleAccountingFailure(int $userId, int $deltaBytes, Throwable $exception): void
	{
		LoggerFactory::create(feature: static::LOG_FEATURE)->error(
			'Used size of user {userId} was not moved by {deltaBytes} bytes: {exception}',
			[
				'userId' => $userId,
				'deltaBytes' => $deltaBytes,
				'exception' => $exception,
			],
		);

		try
		{
			$this->repository->markForRecalculation($userId);
		}
		catch (Throwable)
		{
			// Nothing is left to write the failure down with: the drift of the row is found by the
			// sweep that verifies every counter anyway.
		}

		unset($this->rows[$userId]);
	}

	private function writeDelta(int $userId, int $deltaBytes): void
	{
		if ($deltaBytes === 0)
		{
			return;
		}

		$this->repository->applyDelta($userId, $deltaBytes);
		unset($this->rows[$userId]);
	}

	private function markForRecalculation(int $userId): void
	{
		$this->repository->markForRecalculation($userId);
		unset($this->rows[$userId]);
	}
}
