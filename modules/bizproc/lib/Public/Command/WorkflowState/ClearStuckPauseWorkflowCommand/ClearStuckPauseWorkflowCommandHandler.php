<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Command\WorkflowState\ClearStuckPauseWorkflowCommand;

use Bitrix\Bizproc\Activity\Enum\ResumeWorkflowQueue;
use Bitrix\Bizproc\Internal\Repository\WorkflowStateRepository\WorkflowStateRepository;
use Bitrix\Bizproc\Internal\Service\Scheduler\Messenger\Model\WorkflowResumeMessageTable;
use Bitrix\Bizproc\Internal\Service\WorkflowState\StuckPauseCandidateRegistry;
use Bitrix\Bizproc\Internal\Service\WorkflowState\StuckPauseWorkflowDetector;
use Bitrix\Bizproc\SchedulerEventTable;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\Main\Type\DateTime;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class ClearStuckPauseWorkflowCommandHandler
{
	private const SWEEP_WINDOW_START_OPTION = 'clear_stuck_pause_sweep_from';
	private const SWEPT_UNTIL_OPTION = 'clear_stuck_pause_swept_until';
	private const UNREGISTERED_FROM_OPTION = 'clear_stuck_pause_unregistered_from';
	private const LOGGER_ID = 'bizproc.workflow.stuckPause';
	private const WORKFLOW_LOCK_PREFIX = 'bizproc_';
	private const NANOSECONDS_PER_SECOND = 1_000_000_000;
	private const REMOVED = 'removed';
	private const ALIVE = 'alive';
	private const LOCK_BUSY = 'lockBusy';

	private ?LoggerInterface $logger = null;

	public function __construct(
		private readonly WorkflowStateRepository $workflowStateRepository,
		private readonly StuckPauseWorkflowDetector $stuckPauseWorkflowDetector,
	)
	{
	}

	public function __invoke(ClearStuckPauseWorkflowCommand $command): ClearStuckPauseWorkflowResult
	{
		$startedAt = hrtime(true);

		$graceDays = max(1, (int)Option::get('bizproc', 'clear_stuck_pause_grace_days', StuckPauseWorkflowDetector::DEFAULT_GRACE_DAYS));
		$modifiedBefore = DateTime::createFromTimestamp(time() - $graceDays * 86400);
		$modifiedFrom = DateTime::createFromTimestamp($this->getSweepWindowStart($modifiedBefore));

		$candidateRegistry = new StuckPauseCandidateRegistry();

		$unregisteredFrom = $this->getUnregisteredFrom();
		if ($command->cursor === null && $unregisteredFrom !== null)
		{
			$this->deleteUnregisteredFrom();
			$unregisteredFrom = null;
		}
		$storedUnregisteredFrom = $unregisteredFrom;

		$cursor = $command->cursor ?? StuckPauseSweepCursor::start();
		$limitLeft = $command->limit;
		$isRunOver = false;

		foreach ($candidateRegistry->getConfirmedIds($limitLeft) as $workflowId)
		{
			$this->deleteIfConfirmedStuck($workflowId, $candidateRegistry);

			$limitLeft--;
			$isRunOver = $this->isRunOver($limitLeft, $startedAt, $command->timeBudgetSeconds);
			if ($isRunOver)
			{
				break;
			}
		}

		while (!$isRunOver && $cursor !== null)
		{
			$rows = $this->fetchCandidatesPage($cursor, $modifiedFrom, $modifiedBefore, $limitLeft);
			foreach ($rows as $row)
			{
				$workflowId = (string)$row['ID'];
				$modifiedTimestamp = $row['MODIFIED']->getTimestamp();
				if (!$this->deleteIfConfirmedStuck($workflowId, $candidateRegistry))
				{
					$unregisteredFrom = min($unregisteredFrom ?? $modifiedTimestamp, $modifiedTimestamp);
				}
				$cursor = $cursor->withPosition($modifiedTimestamp, $workflowId);

				$limitLeft--;
				$isRunOver = $this->isRunOver($limitLeft, $startedAt, $command->timeBudgetSeconds);
				if ($isRunOver)
				{
					break;
				}
			}

			if (!$isRunOver)
			{
				$cursor = $cursor->nextStage();
			}
		}

		$candidateRegistry->save();

		if ($cursor === null)
		{
			$this->closeSweepWindow($modifiedBefore, $unregisteredFrom);
		}
		elseif ($unregisteredFrom !== $storedUnregisteredFrom)
		{
			Option::set('bizproc', self::UNREGISTERED_FROM_OPTION, (string)$unregisteredFrom);
		}

		return new ClearStuckPauseWorkflowResult($cursor);
	}

	private function isRunOver(int $limitLeft, int $startedAt, int $timeBudgetSeconds): bool
	{
		return
			$limitLeft <= 0
			|| hrtime(true) - $startedAt >= $timeBudgetSeconds * self::NANOSECONDS_PER_SECOND
		;
	}

	/**
	 * @return list<array{ID: string, MODIFIED: DateTime}>
	 */
	private function fetchCandidatesPage(
		StuckPauseSweepCursor $cursor,
		DateTime $modifiedFrom,
		DateTime $modifiedBefore,
		int $limit,
	): array
	{
		return match ($cursor->stage)
		{
			StuckPauseSweepCursor::STAGE_SUSPENDED => $this->workflowStateRepository->getSuspendedPauseCandidatesPage(
				$modifiedFrom,
				$modifiedBefore,
				$limit,
				$cursor->afterModifiedTimestamp,
				$cursor->afterWorkflowId,
			),
			StuckPauseSweepCursor::STAGE_STALE_LOCKED => $this->workflowStateRepository->getStaleLockedCandidatesPage(
				$modifiedFrom,
				$modifiedBefore,
				$limit,
				$cursor->afterModifiedTimestamp,
				$cursor->afterWorkflowId,
			),
		};
	}

	/**
	 * @return bool false for a stuck candidate that is neither confirmed nor taken by the full registry
	 */
	private function deleteIfConfirmedStuck(string $workflowId, StuckPauseCandidateRegistry $candidateRegistry): bool
	{
		if (!$this->stuckPauseWorkflowDetector->isStuck($workflowId))
		{
			$candidateRegistry->forget($workflowId);

			return true;
		}

		if (!$candidateRegistry->isConfirmed($workflowId))
		{
			return $candidateRegistry->remember($workflowId);
		}

		if ($this->killStillStuckUnderLock($workflowId) === self::LOCK_BUSY)
		{
			$candidateRegistry->postpone($workflowId);
		}
		else
		{
			// A workflow that revived under the lock is forgotten too: being stuck again takes two new
			// sightings at least twelve hours apart.
			$candidateRegistry->forget($workflowId);
		}

		return true;
	}

	/**
	 * The runtime takes ownership of an instance under the same named lock (CBPWorkflowPersister), so a
	 * verdict reached outside of it may be stale by the moment of the removal: the instance is checked
	 * again under the lock. A busy lock means the instance is executing right now, and its recheck waits.
	 *
	 * @return string one of self::REMOVED, self::ALIVE, self::LOCK_BUSY
	 */
	private function killStillStuckUnderLock(string $workflowId): string
	{
		$connection = Application::getConnection();
		if (!$connection->lock(self::WORKFLOW_LOCK_PREFIX . $workflowId))
		{
			return self::LOCK_BUSY;
		}

		try
		{
			if (!$this->stuckPauseWorkflowDetector->isStuck($workflowId))
			{
				return self::ALIVE;
			}

			$this->logRemoval($workflowId);

			// Legacy b_agent wake-up subscriptions (CBPSchedulerService::OnAgent/repeatEvent) are not
			// deleted here: on next run they hit INSTANCE_NOT_FOUND and self-remove (empty eval result).
			\CBPDocument::killWorkflow($workflowId, false);
			SchedulerEventTable::deleteByWorkflow($workflowId);
			$this->deletePendingResumeMessages($workflowId);

			return self::REMOVED;
		}
		finally
		{
			$connection->unlock(self::WORKFLOW_LOCK_PREFIX . $workflowId);
		}
	}

	/**
	 * The window only has to sight a candidate: a recorded one is confirmed by its recheck by id, whatever
	 * the window. It is never narrower than the lifetime of a sighting below its ceiling, since raising the
	 * grace period moves the ceiling back, below the floor the previous pass left behind, and would close it.
	 */
	private function getSweepWindowStart(DateTime $modifiedBefore): int
	{
		$sweptFrom = max(0, (int)Option::get('bizproc', self::SWEEP_WINDOW_START_OPTION, '0'));

		return min($sweptFrom, $modifiedBefore->getTimestamp() - StuckPauseCandidateRegistry::SIGHTING_TTL);
	}

	/**
	 * The next pass starts a sighting lifetime below the ceiling of the pass before the finished one (0 for
	 * the very first one). A stuck candidate the full registry did not take during the finished pass has
	 * nothing but the window to be sighted again, so the next pass starts no higher than its MODIFIED; the
	 * bound belongs to the finished pass and is dropped with it.
	 */
	private function closeSweepWindow(DateTime $sweptUntil, ?int $unregisteredFrom): void
	{
		$previousSweptUntil = (int)Option::get('bizproc', self::SWEPT_UNTIL_OPTION, '0');
		$sweepFrom = max(0, $previousSweptUntil - StuckPauseCandidateRegistry::SIGHTING_TTL);

		if ($unregisteredFrom !== null)
		{
			$sweepFrom = min($sweepFrom, $unregisteredFrom);
			$this->deleteUnregisteredFrom();
		}

		Option::set('bizproc', self::SWEEP_WINDOW_START_OPTION, (string)$sweepFrom);
		Option::set('bizproc', self::SWEPT_UNTIL_OPTION, (string)$sweptUntil->getTimestamp());
	}

	private function getUnregisteredFrom(): ?int
	{
		$value = Option::get('bizproc', self::UNREGISTERED_FROM_OPTION, '');

		return \CBPHelper::isEmptyValue($value) ? null : (int)$value;
	}

	private function deleteUnregisteredFrom(): void
	{
		Option::delete('bizproc', ['name' => self::UNREGISTERED_FROM_OPTION]);
	}

	private function deletePendingResumeMessages(string $workflowId): void
	{
		WorkflowResumeMessageTable::deleteByFilter([
			'=QUEUE_ID' => ResumeWorkflowQueue::values(),
			'=ITEM_ID' => $workflowId,
		]);
	}

	// Removal takes the instance, the state and the tracking with it: the trail is read while the rows
	// are still there.
	private function logRemoval(string $workflowId): void
	{
		$instance = WorkflowInstanceTable::query()
			->setSelect(['MODULE_ID', 'ENTITY', 'DOCUMENT_ID', 'WORKFLOW_TEMPLATE_ID', 'STATUS', 'MODIFIED'])
			->where('ID', $workflowId)
			->fetch() ?: []
		;

		$this->getLogger()->warning(
			'Bizproc stuck pause sweep removed workflow {workflowId} confirmed stuck by two sightings'
			. ' at least twelve hours apart: template {templateId}, document {moduleId}/{entity}/{documentId},'
			. ' status {status}, modified {modified}',
			[
				'workflowId' => $workflowId,
				'templateId' => (string)($instance['WORKFLOW_TEMPLATE_ID'] ?? ''),
				'moduleId' => (string)($instance['MODULE_ID'] ?? ''),
				'entity' => (string)($instance['ENTITY'] ?? ''),
				'documentId' => (string)($instance['DOCUMENT_ID'] ?? ''),
				'status' => (string)($instance['STATUS'] ?? ''),
				'modified' => (string)($instance['MODIFIED'] ?? ''),
			],
		);
	}

	private function getLogger(): LoggerInterface
	{
		return $this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();
	}
}
