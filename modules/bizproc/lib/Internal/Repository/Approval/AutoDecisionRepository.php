<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Repository\Approval;

use Bitrix\Bizproc\Internal\Model\Approval\AutoDecisionTable;
use Bitrix\Bizproc\Workflow\Task\TaskUserTable;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Type\DateTime;

/**
 * Storage of the marks of the decisions taken by the approval automation. A mark belongs to a task and its
 * performer and keeps the status the automation answered with; the status of the performer itself stays in
 * b_bp_task_user.
 */
class AutoDecisionRepository
{
	/**
	 * The first mark of a pair stays: a second write of the same task and performer changes nothing.
	 */
	public function add(int $taskId, int $userId, string $workflowId, int $status): bool
	{
		return AutoDecisionTable::addInsertIgnore([
			'TASK_ID' => $taskId,
			'USER_ID' => $userId,
			'WORKFLOW_ID' => $workflowId,
			'STATUS' => $status,
			'CREATED' => new DateTime(),
		])->isSuccess();
	}

	/**
	 * The performer of a task together with the mark of the automation, in one query.
	 *
	 * @return array{STATUS: int, AUTO_STATUS: ?int}|null null when the user is not a performer of the task
	 */
	public function findPerformer(int $taskId, int $userId): ?array
	{
		$row =
			TaskUserTable::query()
				->setSelect(['STATUS', 'AUTO_STATUS' => 'AUTO_DECISION.STATUS'])
				->registerRuntimeField(
					(new Reference(
						'AUTO_DECISION',
						AutoDecisionTable::class,
						Join::on('this.TASK_ID', 'ref.TASK_ID')->whereColumn('this.USER_ID', 'ref.USER_ID'),
					))->configureJoinType(Join::TYPE_LEFT)
				)
				->where('TASK_ID', $taskId)
				->where('USER_ID', $userId)
				->setLimit(1)
				->exec()
				->fetch()
		;

		if (!$row)
		{
			return null;
		}

		return [
			'STATUS' => (int)$row['STATUS'],
			'AUTO_STATUS' => $row['AUTO_STATUS'] === null ? null : (int)$row['AUTO_STATUS'],
		];
	}

	/**
	 * @param int[] $taskIds
	 * @return array<int, array<int, int>> statuses by task and performer
	 */
	public function getByTaskIds(array $taskIds): array
	{
		$taskIds = array_values(array_unique(array_filter(
			array_map('intval', $taskIds),
			static fn(int $taskId) => $taskId > 0,
		)));

		if (!$taskIds)
		{
			return [];
		}

		$rows = AutoDecisionTable::getList([
			'select' => ['TASK_ID', 'USER_ID', 'STATUS'],
			'filter' => ['@TASK_ID' => $taskIds],
		]);

		$marks = [];
		while ($row = $rows->fetch())
		{
			$marks[(int)$row['TASK_ID']][(int)$row['USER_ID']] = (int)$row['STATUS'];
		}

		return $marks;
	}

	public function deleteByTaskId(int $taskId): void
	{
		if ($taskId <= 0)
		{
			return;
		}

		AutoDecisionTable::deleteByFilter(['=TASK_ID' => $taskId]);
	}

	public function deleteByWorkflowId(string $workflowId): void
	{
		if ($workflowId === '')
		{
			return;
		}

		AutoDecisionTable::deleteByFilter(['=WORKFLOW_ID' => $workflowId]);
	}
}
