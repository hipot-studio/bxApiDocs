<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate;

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunStatus;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\RunPhase;
use Bitrix\Crm\V2\Internal\Entity\Duplicate\SearchRule;
use Bitrix\Crm\V2\Internal\Integration\Im\RunCompletionNotifier;
use Bitrix\Crm\V2\Internal\Integration\Pull\RunNotifier;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchGroupRepository;
use Bitrix\Crm\V2\Internal\Repository\Duplicate\SearchRunRepository;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifier;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Notification\RunFinishedNotifiers;
use Bitrix\Crm\V2\Internal\Service\Duplicate\Selection\SelectionSnapshot;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Collection;

/** Enqueues, stops and cancels a run under a named lock scoped to "one user, one type". */
final class RunQueue
{
	private const LOCK_TIMEOUT = 5;

	public function __construct(
		private readonly SearchRunRepository $runs = new SearchRunRepository(),
		private readonly RunLock $lock = new RunLock(),
		private readonly RunFinishedNotifier $notifier = new RunNotifier(),
		private readonly RunFinishedNotifier $personalNotifier = new RunCompletionNotifier(),
		private readonly SearchBucketStorage $bucketStorage = new SearchBucketStorage(),
		private readonly SearchGroupRepository $groups = new SearchGroupRepository(),
		private readonly SearchStorageSchema $schema = new SearchStorageSchema(),
	)
	{
	}

	/**
	 * @param int[]|null $entityIds selected rows; null or empty means "the whole filtered list"
	 * @param array|null $rawFilter grid filter value as sent by the client; null means "use the
	 *     filter the user currently has saved for this grid"
	 */
	public function enqueue(
		int $userId,
		int $entityTypeId,
		string $gridId,
		SearchRule $rule,
		?array $entityIds,
		?array $rawFilter,
		bool $autoMerge = false,
	): Result
	{
		$result = new Result();
		if ($userId <= 0)
		{
			// First of two guards: no query with permissions may be built for an unknown initiator.
			// The second one lives inside both selectors, because USER_ID is read back from the run
			// row long after this method has returned.
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_ACCESS_DENIED'));
		}

		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$lockName = $this->lock->buildQueueLockName($userId, $entityTypeId);

		if (!$connection->lock($lockName, self::LOCK_TIMEOUT))
		{
			// Text belongs to the controller: this service has no lang file of its own.
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_QUEUE_BUSY'));
		}
		$isQueueLocked = true;

		try
		{
			// Only this read needs master: it must not miss a run another request just inserted, or
			// two concurrent enqueue calls for the same user and type could both pass this check.
			$pool->useMasterOnly(true);
			try
			{
				$active = $this->runs->findActiveByUserAndType($userId, $entityTypeId);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}

			if ($active !== null)
			{
				return $result
					->addError(new Error('', 'DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE'))
					->setData(['activeRun' => $active])
				;
			}

			$snapshot = $this->snapshotSelection($userId, $entityTypeId, $gridId, $entityIds, $rawFilter);
			// MySQL 5.6 permits only one named lock per connection. Release the per-user queue lock
			// before taking the type lifecycle lock shared with dynamic type deletion.
			$connection->unlock($lockName);
			$isQueueLocked = false;
			$typeLockName = $this->lock->buildTypeStorageLockName($entityTypeId);
			if (!$connection->lock($typeLockName, self::LOCK_TIMEOUT))
			{
				return $result->addError(new Error('', 'DUPLICATE_SEARCH_QUEUE_BUSY'));
			}

			try
			{
				$pool->useMasterOnly(true);
				try
				{
					$active = $this->runs->findActiveByUserAndType($userId, $entityTypeId);
				}
				finally
				{
					$pool->useMasterOnly(false);
				}
				if ($active !== null)
				{
					return $result
						->addError(new Error('', 'DUPLICATE_SEARCH_RUN_ALREADY_ACTIVE'))
						->setData(['activeRun' => $active])
					;
				}

				if (!$this->schema->isTypeAvailable($entityTypeId))
				{
					return $result->addError(new Error('', 'DUPLICATE_SEARCH_TYPE_UNKNOWN'));
				}

				$this->schema->prepare($entityTypeId);

				$connection->startTransaction();
				try
				{
					$this->runs->markFinishedForCleanup($userId, $entityTypeId);
					$runId = $this->runs->add([
						'USER_ID' => $userId,
						'ENTITY_TYPE_ID' => $entityTypeId,
						'GRID_ID' => $gridId,
						'FILTER' => serialize($snapshot->filter),
						'RULE' => $rule->toJson(),
						'AUTO_MERGE' => $autoMerge ? 'Y' : 'N',
						'STATUS' => RunStatus::Waiting->value,
						'PHASE' => RunPhase::Preparing->value,
						'TOTAL_ITEMS' => 0,
					]);

					$connection->commitTransaction();
				}
				catch (\Throwable $exception)
				{
					$connection->rollbackTransaction();
					throw $exception;
				}

				return $result->setData(['runId' => $runId]);
			}
			finally
			{
				$connection->unlock($typeLockName);
			}
		}
		finally
		{
			if ($isQueueLocked)
			{
				$connection->unlock($lockName);
			}
		}
	}

	/**
	 * A run the agent has never taken (`Waiting`) is removed from the queue right away. A run
	 * already taken is marked `Stopping`: the stop takes effect at the start of its next pass
	 * (`SearchRunner`, phase 4).
	 *
	 * Taken under the very same per-run pass lock `SearchRunner::runPass()` holds, because this is
	 * a read-then-write against a row that pass is also reading and writing. Without it the two
	 * interleave: the pass re-reads the run under its lock, sees `Waiting`, and spends real time in
	 * guardInitiator() and guardAccess() before it writes `Running`. A stop landing inside that
	 * window read `Waiting` too, moved the run straight to `Stopped` and sent the finish
	 * notification — and the pass, still holding its own snapshot, wrote `Running` over it and ran
	 * the search to completion, notifying a second time. The user got "остановлено" and then
	 * "готово" for one run they had stopped.
	 */
	public function requestStop(int $userId, int $runId): Result
	{
		$connection = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$lockName = $this->lock->buildPassLockName($runId);

		// A pass holds this lock for its whole duration, so failing to take it is not an error: it
		// is proof the agent has the run in hand right now, which also means the run is no longer
		// `Waiting`. The fast path below is the only one that needs the lock to be safe; marking
		// `Stopping` is a single write the pass itself re-reads before it decides anything.
		$isLocked = $connection->lock($lockName, self::LOCK_TIMEOUT);

		try
		{
			$pool->useMasterOnly(true);
			try
			{
				return $this->stopUnderLock($userId, $runId, $isLocked);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
		finally
		{
			if ($isLocked)
			{
				$connection->unlock($lockName);
			}
		}
	}

	private function stopUnderLock(int $userId, int $runId, bool $isLocked): Result
	{
		$result = new Result();
		$run = $this->runs->getById($runId);
		if ($run === null || (int)$run['USER_ID'] !== $userId)
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_RUN_NOT_FOUND'));
		}

		$status = RunStatus::from($run['STATUS']);
		if (!$status->isActive())
		{
			return $result->addError(new Error('', 'DUPLICATE_SEARCH_RUN_ALREADY_FINISHED'));
		}

		if ($status === RunStatus::Waiting && $isLocked)
		{
			// The agent never took this run, so there is nothing to cooperate with — it leaves the
			// queue right away, straight to the terminal state. Still a terminal transition, so it
			// still owes the initiator the same finish notification a run stopped mid-pass gets
			// from SearchRunner::finishRun() (С3): `Stopped` must not go out silently just because
			// this particular path never goes through the agent.
			$foundGroups = null;
			if ($run['PHASE'] === RunPhase::Groups->value)
			{
				$foundGroups = $this->groups->countGroups($runId);
			}

			if (!$this->runs->stopIfWaiting($runId, $foundGroups))
			{
				return $result->addError(new Error('', 'DUPLICATE_SEARCH_RUN_ALREADY_FINISHED'));
			}
			RunFinishedNotifiers::notifyBoth(
				$this->notifier,
				$this->personalNotifier,
				$userId,
				$runId,
				(int)$run['ENTITY_TYPE_ID'],
				RunStatus::Stopped,
				$foundGroups ?? (int)$run['FOUND_GROUPS'],
			);
		}
		else
		{
			if (!$this->runs->markStoppingIfActive($runId))
			{
				return $result->addError(new Error('', 'DUPLICATE_SEARCH_RUN_ALREADY_FINISHED'));
			}
		}

		return $result->setData(['runId' => $runId]);
	}

	/** Schedules removal only when the run's cleanup lifecycle guard is met. */
	public function cancel(int $runId, string $mode = 'lostInitiator'): bool
	{
		if (!in_array($mode, ['lostInitiator', 'replacement'], true))
		{
			return false;
		}

		return $this->bucketStorage->scheduleFullCleanup($runId, $mode);
	}

	private function snapshotSelection(
		int $userId,
		int $entityTypeId,
		string $gridId,
		?array $entityIds,
		?array $rawFilter,
	): SelectionSnapshot
	{
		if (!empty($entityIds))
		{
			$ids = $entityIds;
			Collection::normalizeArrayValuesByInt($ids);

			return new SelectionSnapshot($entityTypeId, $gridId, ['@ID' => $ids]);
		}

		$filterFactory = Container::getInstance()->getFilterFactory();
		$filter = $filterFactory->getFilter($filterFactory::getSettingsByGridId($entityTypeId, $gridId));

		// getFilterValue() without an explicit value reads the filter the user has right now, which
		// by the time the agent runs is no longer the filter the run was started with.
		$value = $rawFilter === null
			? $filterFactory->getFilterValue($entityTypeId, $filter, $userId)
			: $filter->getValue($rawFilter);

		return new SelectionSnapshot($entityTypeId, $gridId, $value);
	}
}
