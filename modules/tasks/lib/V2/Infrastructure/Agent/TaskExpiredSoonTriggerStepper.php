<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Infrastructure\Agent;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Update\Stepper;
use Bitrix\Bizproc\Workflow\Template\Entity\WorkflowTemplateTriggerTable;
use Bitrix\Tasks\Integration\Bizproc\Listener;
use Bitrix\Tasks\Internals\Task\Status;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\Service\ExpiredSoonTriggerScheduleService;
use Bitrix\Tasks\V2\Internal\Integration\Bizproc\TaskExpiredSoonTrigger;
use Bitrix\Tasks\V2\Internal\Model\ExpiredSoonTriggerScheduleTable;

/**
 * Fires the moments the schedule has reached, one portion of rows per run.
 *
 * A row is deleted before its scenario is started (ALG-02), so no portion can hand the same moment to
 * the next one. The opposite risk is the one the feature carries on purpose: a portion that dies
 * between the deletion and the start loses that single firing, which costs the user less than the same
 * scenario running twice.
 *
 * The scenario starts outside any transaction and holds no lock on the task on purpose: automation must
 * never keep users from working with the task. A task changed while its scenario is being started may
 * therefore be seen by the scenario in either state - an accepted risk.
 *
 * The stepper binds no agent of its own - it would unbind itself the first time the schedule holds
 * nothing due. TaskExpiredSoonTriggerAgent runs it instead.
 */
final class TaskExpiredSoonTriggerStepper extends Stepper
{
	protected static $moduleId = 'tasks';

	private const BATCH_SIZE_OPTION = 'b_task_expired_soon_trigger_batch_size';
	private const DEFAULT_BATCH_SIZE = 20;

	/**
	 * @param array $option the portion carries no state of its own: what is left to do is the table
	 *     itself, and a row leaves it as soon as it is taken.
	 */
	public function execute(array &$option): bool
	{
		$batchSize = self::getBatchSize();

		$rows = $this->buildDueRowsQuery(new DateTime(), $batchSize)->fetchAll();
		if ($rows === [])
		{
			return self::FINISH_EXECUTION;
		}

		foreach ($rows as $row)
		{
			$this->startScheduledWorkflow($row);
		}

		// A full portion is the only sign that moments may be left: reading the table again would cost
		// a query to learn what the next run learns anyway.
		return count($rows) < $batchSize ? self::FINISH_EXECUTION : self::CONTINUE_EXECUTION;
	}

	/** The order is the one the index of the table is built for, and it keeps the portions stable. */
	private function buildDueRowsQuery(DateTime $now, int $limit): Query
	{
		return ExpiredSoonTriggerScheduleTable::query()
			->setSelect(['ID', 'TASK_ID', 'TEMPLATE_ID', 'TRIGGER_NAME', 'FIRE_AT'])
			->where('FIRE_AT', '<=', $now)
			->setOrder(['FIRE_AT' => 'ASC', 'ID' => 'ASC'])
			->setLimit($limit)
		;
	}

	/**
	 * The deletion is the claim: it runs in autocommit, so of two portions holding the same row only the
	 * one that actually removed it goes on to read the task and start the scenario.
	 *
	 * @param array{ID: int|string, TASK_ID: int|string, TEMPLATE_ID: int|string, TRIGGER_NAME: string, FIRE_AT: DateTime} $row
	 */
	private function startScheduledWorkflow(array $row): void
	{
		$deleteResult = ExpiredSoonTriggerScheduleTable::delete((int)$row['ID']);
		if (
			Application::getConnection()->getAffectedRowsCount() !== 1
			|| !$deleteResult->isSuccess()
		)
		{
			return;
		}

		$taskId = (int)$row['TASK_ID'];
		$task = $this->fetchTask($taskId);
		if (!$this->isCurrentScheduledWorkflow($row, $task))
		{
			return;
		}

		Listener::onTaskExpiredSoonTrigger(
			$taskId,
			(int)$row['TEMPLATE_ID'],
			(string)$row['TRIGGER_NAME'],
			$task['DEADLINE'],
		);
	}

	/**
	 * @param array{ID: int|string, TASK_ID: int|string, TEMPLATE_ID: int|string, TRIGGER_NAME: string, FIRE_AT: DateTime} $row
	 * @param array{DEADLINE: DateTime, STATUS: int|string, ZOMBIE: string}|null $task
	 */
	private function isCurrentScheduledWorkflow(array $row, ?array $task): bool
	{
		if (!$this->canStartWorkflow($task))
		{
			return false;
		}
		if (!Loader::includeModule('bizproc') || !class_exists(WorkflowTemplateTriggerTable::class))
		{
			return false;
		}

		$trigger = WorkflowTemplateTriggerTable::query()
			->setSelect(['APPLY_RULES'])
			->where('TEMPLATE_ID', (int)$row['TEMPLATE_ID'])
			->where('TRIGGER_NAME', (string)$row['TRIGGER_NAME'])
			->where('TRIGGER_TYPE', TaskExpiredSoonTrigger::TRIGGER_TYPE)
			->setLimit(1)
			->fetch()
		;
		$rules = $trigger['APPLY_RULES'] ?? null;
		if (!is_array($rules))
		{
			return false;
		}

		$expectedFireAt = ExpiredSoonTriggerScheduleService::resolveFireAt(
			$task['DEADLINE'],
			$rules,
			DateTime::createFromTimestamp(0),
		);

		return $expectedFireAt?->getTimestamp() === $row['FIRE_AT']->getTimestamp();
	}

	/** @return array{DEADLINE: DateTime, STATUS: int|string, ZOMBIE: string}|null */
	private function fetchTask(int $taskId): ?array
	{
		$task = TaskTable::query()
			->setSelect(['DEADLINE', 'STATUS', 'ZOMBIE'])
			->where('ID', $taskId)
			->setLimit(1)
			->fetch()
		;

		return is_array($task) ? $task : null;
	}

	/** @param array{DEADLINE: DateTime, STATUS: int|string, ZOMBIE: string}|null $task */
	private function canStartWorkflow(?array $task): bool
	{
		return $task !== null
			&& $task['DEADLINE'] instanceof DateTime
			&& $task['ZOMBIE'] === 'N'
			&& !in_array(
				(int)$task['STATUS'],
				[Status::SUPPOSEDLY_COMPLETED, Status::COMPLETED, Status::DEFERRED],
				true,
			)
		;
	}

	private static function getBatchSize(): int
	{
		$batchSize = (int)Option::get('tasks', self::BATCH_SIZE_OPTION, (string)self::DEFAULT_BATCH_SIZE);

		return $batchSize > 0 ? $batchSize : self::DEFAULT_BATCH_SIZE;
	}
}
