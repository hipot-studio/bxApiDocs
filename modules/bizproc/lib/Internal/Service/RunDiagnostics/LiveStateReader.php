<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

use Bitrix\Bizproc\Internal\Service\WorkflowState\PauseWakeChecker;
use Bitrix\Bizproc\Internal\Service\WorkflowState\StuckPauseActivityInfo;
use Bitrix\Bizproc\Workflow\Entity\WorkflowInstanceTable;
use Bitrix\Bizproc\Workflow\Task\TaskTable;
use Bitrix\Main\Type\DateTime;

/**
 * What a live run is doing at the moment of the read, by activity: waiting for a task, a timer or an event, or
 * executing. The stored state is unpacked once and without the lock of the run, the run is not changed.
 */
final class LiveStateReader
{
	public const STATE_RUNNING = 'running';
	public const STATE_WAITING = 'waiting';

	public const WAIT_TASK = 'task';
	public const WAIT_TIMER = 'timer';
	public const WAIT_EVENT = 'event';

	public function __construct(private readonly PauseWakeChecker $pauseWakeChecker = new PauseWakeChecker())
	{
	}

	/**
	 * @return array<string, array{state: 'running'|'waiting', waitKind: ?string}>|null activity name => what it does;
	 *     null - the run is not live; an empty map - the state of the run does not restore
	 */
	public function read(string $workflowId): ?array
	{
		if ($workflowId === '')
		{
			return null;
		}

		$instance = WorkflowInstanceTable::query()
			->setSelect(['ID', 'MODIFIED', 'OWNER_ID', 'OWNED_UNTIL'])
			->where('ID', $workflowId)
			->fetch()
		;
		if (!$instance)
		{
			return null;
		}

		$root = $this->unpack($workflowId);
		if ($root === null)
		{
			return [];
		}

		try
		{
			return $this->classify($workflowId, $root, $instance);
		}
		catch (\Throwable)
		{
			return [];
		}
	}

	private function classify(string $workflowId, \CBPActivity $root, array $instance): array
	{
		$states = [];
		foreach ($this->readTaskActivities($workflowId) as $activityName)
		{
			$states[$activityName] = $this->waiting(self::WAIT_TASK);
		}

		$pauseNames = array_map(
			static fn(StuckPauseActivityInfo $pause): string => $pause->name,
			$this->pauseWakeChecker->findExecutingPauseActivities($root),
		);
		if ($pauseNames && $this->pauseWakeChecker->hasLiveWake($workflowId, $root, $instance))
		{
			foreach ($pauseNames as $name)
			{
				$states[$name] ??= $this->waiting(self::WAIT_TIMER);
			}
		}

		$subscribed = [];
		foreach ((array)$root->arEventsMap as $eventName => $handlers)
		{
			$eventName = (string)$eventName;
			if (empty($handlers))
			{
				continue;
			}
			$subscribed[$eventName] = true;
			if (!in_array($eventName, $pauseNames, true))
			{
				$states[$eventName] ??= $this->waiting(self::WAIT_EVENT);
			}
		}

		if ($this->isLocked($instance))
		{
			foreach ($root->walkRecursive() as $activity)
			{
				$name = $activity->getName();
				if (
					$activity->executionStatus === \CBPActivityExecutionStatus::Executing
					&& !$activity instanceof \CBPCompositeActivity
					&& !isset($subscribed[$name])
					&& !in_array($name, $pauseNames, true)
				)
				{
					$states[$name] ??= ['state' => self::STATE_RUNNING, 'waitKind' => null];
				}
			}
		}

		return $states;
	}

	/** @return list<string> */
	private function readTaskActivities(string $workflowId): array
	{
		$rows = TaskTable::query()
			->setSelect(['ACTIVITY_NAME'])
			->where('WORKFLOW_ID', $workflowId)
			->where('STATUS', \CBPTaskStatus::Running)
			->fetchAll()
		;

		return array_values(array_unique(array_map(
			static fn(array $row): string => (string)$row['ACTIVITY_NAME'],
			$rows,
		)));
	}

	private function isLocked(array $instance): bool
	{
		$ownedUntil = $instance['OWNED_UNTIL'] ?? null;

		return $ownedUntil instanceof DateTime
			&& (string)($instance['OWNER_ID'] ?? '') !== ''
			&& $ownedUntil->getTimestamp() > time()
		;
	}

	private function waiting(string $kind): array
	{
		return ['state' => self::STATE_WAITING, 'waitKind' => $kind];
	}

	/**
	 * The same unpacking as {@see \Bitrix\Bizproc\Internal\Service\RunScan\Stall\WaitClassifier}: without the lock of
	 * the run, the root bound to the run the way the engine loads it.
	 */
	private function unpack(string $workflowId): ?\CBPActivity
	{
		try
		{
			$root = \CBPWorkflowPersister::getPersister()->loadWorkflow($workflowId, true);
			if ($root instanceof \CBPCompositeActivity)
			{
				(new \CBPWorkflow($workflowId, \CBPRuntime::getRuntime()))->reload($root);
			}
		}
		catch (\Throwable)
		{
			return null;
		}

		return $root instanceof \CBPActivity ? $root : null;
	}
}
