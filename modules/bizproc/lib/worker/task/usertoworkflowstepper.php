<?php

namespace Bitrix\Bizproc\Worker\Task;

use Bitrix\Bizproc\Workflow\Entity\WorkflowUserTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main;
use Bitrix\Main\Type\DateTime;

class UserToWorkflowStepper extends Main\Update\Stepper
{
	protected static $moduleId = 'bizproc';

	private const STEP_ROWS_LIMIT = 100;

	public function execute(array &$option)
	{
		$userId = (int)$this->getOuterParams()[0];
		$lastId = (int)($this->getOuterParams()[1] ?? 0);

		$query = TaskUserTable::query()
			->setSelect([
				'ID',
				'STATUS',
				'DATE_UPDATE',
				'WORKFLOW_ID' => 'USER_TASKS.WORKFLOW_ID',
				'INSTANCE_ID' => 'USER_TASKS.WORKFLOW_INSTANCE.ID',
			])
			->where('USER_ID', $userId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(self::STEP_ROWS_LIMIT)
		;
		if ($lastId > 0)
		{
			$query->where('ID', '<', $lastId);
		}

		$tasks = $query->fetchAll();

		if (empty($tasks))
		{
			return self::FINISH_EXECUTION;
		}

		$this->setOuterParams([$userId, (int)end($tasks)['ID']]);

		WorkflowUserTable::mergeUserRows($userId, $this->collapseTasksByWorkflow($tasks));

		return self::CONTINUE_EXECUTION;
	}

	/**
	 * One row per workflow: an active task outweighs a completed one, the latest date wins.
	 * IS_AUTHOR is not set, so a stored row keeps its authorship. A row written from the tasks of an earlier
	 * step is collapsed the same way by WorkflowUserTable::mergeUserRows().
	 */
	private function collapseTasksByWorkflow(array $tasks): array
	{
		$rows = [];
		foreach ($tasks as $task)
		{
			$workflowId = (string)$task['WORKFLOW_ID'];
			if ($workflowId === '')
			{
				continue;
			}

			$taskStatus = (int)$task['STATUS'] === \CBPTaskUserStatus::Waiting
				? WorkflowUserTable::TASK_STATUS_ACTIVE
				: WorkflowUserTable::TASK_STATUS_COMPLETED
			;
			$modified = $task['DATE_UPDATE'] instanceof DateTime ? $task['DATE_UPDATE'] : new DateTime();
			$collapsed = $rows[$workflowId] ?? null;

			$rows[$workflowId] = [
				'WORKFLOW_STATUS' => $task['INSTANCE_ID'] === null
					? WorkflowUserTable::WORKFLOW_STATUS_COMPLETED
					: WorkflowUserTable::WORKFLOW_STATUS_ACTIVE
				,
				'TASK_STATUS' => max($taskStatus, $collapsed['TASK_STATUS'] ?? $taskStatus),
				'MODIFIED' => WorkflowUserTable::getLaterDate($collapsed['MODIFIED'] ?? null, $modified),
			];
		}

		return $rows;
	}

	public static function bindUser(int $userId): void
	{
		static::bind(0, [$userId]);
	}
}
