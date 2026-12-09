<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunScan\Stall;

use Bitrix\Bizproc\Internal\Service\RunScan\Contract\RunScanBudget;
use Bitrix\Bizproc\Internal\Service\WorkflowState\PauseWakeChecker;
use Bitrix\Bizproc\Internal\Service\WorkflowState\StuckPauseActivityInfo;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\Type\DateTime;
use CBPActivity;
use CBPCompositeActivity;
use CBPRuntime;
use CBPTaskStatus;
use CBPWorkflow;
use CBPWorkflowPersister;

/**
 * Tells what an idle run waits for, from the cheap checks to the dear one: an expired lock (a step crashed
 * halfway) is no wait at all; a task in work is «задание»; only then the state of the run is unpacked - a pause
 * with a live wake-up is «таймер», any other subscription of the run (an external event, a subscription of the
 * scheduler, the wait for a child run) is «внешнее событие».
 */
final class WaitClassifier
{
	private readonly PauseWakeChecker $pauseWakeChecker;

	/** @var array<string, array{ID: int, NAME: string}|null> the earliest task in work read ahead, by id of the run */
	private array $tasks = [];

	public function __construct(?PauseWakeChecker $pauseWakeChecker = null)
	{
		$this->pauseWakeChecker = $pauseWakeChecker ?? new PauseWakeChecker();
	}

	/**
	 * @param array{
	 *     ID: string,
	 *     MODIFIED?: DateTime|null,
	 *     OWNER_ID?: string|null,
	 *     OWNED_UNTIL?: DateTime|null,
	 * } $instance the row of b_bp_workflow_instance
	 * @param DateTime|null $now the moment of the pass the lock is compared with, the current time by default
	 * @return WaitClassification|null null - the pass has no unpacking left to decide the run
	 */
	public function classify(array $instance, RunScanBudget $budget, ?DateTime $now = null): ?WaitClassification
	{
		if ($this->hasExpiredLock($instance, $now))
		{
			return WaitClassification::none();
		}

		$workflowId = (string)$instance['ID'];

		$task = $this->findEarliestTask($workflowId);
		if ($task !== null)
		{
			return WaitClassification::task((int)$task['ID'], (string)$task['NAME']);
		}

		if (!$budget->tryUnpack())
		{
			return null;
		}

		$root = $this->unpack($workflowId);
		if ($root === null)
		{
			return WaitClassification::none();
		}

		if ($this->pauseWakeChecker->hasLiveWake($workflowId, $root, $instance))
		{
			return WaitClassification::timer($root);
		}

		if ($this->hasSubscriptionBesidesPauses($root))
		{
			return WaitClassification::externalEvent($root);
		}

		return WaitClassification::none($root);
	}

	private function hasExpiredLock(array $instance, ?DateTime $now): bool
	{
		$ownedUntil = $instance['OWNED_UNTIL'] ?? null;
		if (!$ownedUntil instanceof DateTime)
		{
			return false;
		}

		$moment = $now?->getTimestamp() ?? time();

		return $ownedUntil->getTimestamp() < $moment - WorkflowInstanceTable::LOCKED_TIME_INTERVAL;
	}

	/**
	 * Reads the earliest task in work of each of the runs by CREATED_DATE and ID, so the classification of them reads
	 * none: what is read ahead stays until the next read ahead. The runs may have many tasks in work, so no read
	 * returns more rows than the runs: the first moment and the least id of each run, then the tasks of those ids. A
	 * task of the least id created after the first moment of its run (ids out of the order of the moments) is not the
	 * earliest one: that run is left to its own read ({@see self::findEarliestTask()}).
	 *
	 * @param list<string> $workflowIds
	 */
	public function readTasksAhead(array $workflowIds): void
	{
		$workflowIds = array_values(array_unique(array_map('strval', $workflowIds)));
		$this->tasks = array_fill_keys($workflowIds, null);
		if ($workflowIds === [])
		{
			return;
		}

		$firsts = TaskTable::query()
			->setSelect(['WORKFLOW_ID', 'FIRST_CREATED', 'FIRST_ID'])
			->registerRuntimeField(new ExpressionField(
				'FIRST_CREATED',
				'MIN(%s)',
				['CREATED_DATE'],
				['data_type' => 'datetime'],
			))
			->registerRuntimeField(new ExpressionField('FIRST_ID', 'MIN(%s)', ['ID'], ['data_type' => 'integer']))
			->whereIn('WORKFLOW_ID', $workflowIds)
			->where('STATUS', CBPTaskStatus::Running)
			->setGroup(['WORKFLOW_ID'])
			->fetchAll()
		;
		if ($firsts === [])
		{
			return;
		}

		$firstCreated = [];
		foreach ($firsts as $row)
		{
			$workflowId = (string)$row['WORKFLOW_ID'];
			// told by its own read unless the task of the least id is of the first moment
			unset($this->tasks[$workflowId]);
			$firstCreated[$workflowId] = $row['FIRST_CREATED'] instanceof DateTime
				? $row['FIRST_CREATED']->getTimestamp()
				: null
			;
		}

		$rows = TaskTable::query()
			->setSelect(['ID', 'NAME', 'WORKFLOW_ID', 'CREATED_DATE'])
			->whereIn('ID', array_map('intval', array_column($firsts, 'FIRST_ID')))
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$workflowId = (string)$row['WORKFLOW_ID'];
			$created = $row['CREATED_DATE'] instanceof DateTime ? $row['CREATED_DATE']->getTimestamp() : null;
			if (array_key_exists($workflowId, $firstCreated) && $created === $firstCreated[$workflowId])
			{
				$this->tasks[$workflowId] = ['ID' => (int)$row['ID'], 'NAME' => (string)$row['NAME']];
			}
		}
	}

	private function findEarliestTask(string $workflowId): ?array
	{
		if (array_key_exists($workflowId, $this->tasks))
		{
			return $this->tasks[$workflowId];
		}

		$task = TaskTable::query()
			->setSelect(['ID', 'NAME'])
			->where('WORKFLOW_ID', $workflowId)
			->where('STATUS', CBPTaskStatus::Running)
			->setOrder(['CREATED_DATE' => 'ASC', 'ID' => 'ASC'])
			->setLimit(1)
			->fetch()
		;

		return $task ?: null;
	}

	/**
	 * The state is read without taking the lock of the run: the classifier changes nothing in it. A run whose
	 * state is gone or does not restore is resumed by nothing.
	 *
	 * The stream keeps only an empty shell of the run ({@see \CBPWorkflow::__sleep()}), and a property the root
	 * does not hold is read through the run, so the root is bound to the run the way the engine loads it.
	 */
	private function unpack(string $workflowId): ?CBPActivity
	{
		try
		{
			$root = CBPWorkflowPersister::getPersister()->loadWorkflow($workflowId, true);
			if ($root instanceof CBPCompositeActivity)
			{
				(new CBPWorkflow($workflowId, CBPRuntime::getRuntime()))->reload($root);
			}
		}
		catch (\Throwable)
		{
			return null;
		}

		return $root instanceof CBPActivity ? $root : null;
	}

	/**
	 * Every wait of a run subscribes to an event of the workflow under the name of its activity. A pause subscribes
	 * as well, and a pause whose wake-up is lost is no wait, so the subscriptions of the pauses are left out.
	 */
	private function hasSubscriptionBesidesPauses(CBPActivity $root): bool
	{
		$pauseNames = array_map(
			static fn(StuckPauseActivityInfo $pause): string => $pause->name,
			$this->pauseWakeChecker->findExecutingPauseActivities($root),
		);

		foreach ($root->arEventsMap as $eventName => $handlers)
		{
			if (!empty($handlers) && !in_array((string)$eventName, $pauseNames, true))
			{
				return true;
			}
		}

		return false;
	}
}
