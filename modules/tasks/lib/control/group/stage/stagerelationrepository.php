<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Kanban\TaskStageTable;

class StageRelationRepository
{
	/**
	 * Reads a stable page of task identifiers linked to one stage of the given board.
	 *
	 * @return array<int, int>
	 */
	public function getTaskIdsPage(
		StageBoardContext $context,
		int $stageId,
		int $offset,
		int $limit,
	): array
	{
		if (
			!$context->isValidForStageSelection()
			|| $stageId <= 0
			|| $offset < 0
			|| $limit <= 0
		)
		{
			return [];
		}
		if ($context->isGroupBoard())
		{
			return $this->getProjectTaskIdsPage($context, $stageId, $offset, $limit);
		}

		$workMode = $context->getStageRelationWorkMode();
		if ($workMode === null)
		{
			return [];
		}

		$query = TaskStageTable::query()
			->setSelect(['TASK_ID'])
			->where('STAGE_ID', $stageId)
			->where('STAGE.ENTITY_TYPE', $workMode)
			->where('STAGE.ENTITY_ID', $context->stagesEntityId)
			->setOrder(['TASK_ID' => 'ASC'])
			->setOffset($offset)
			->setLimit($limit)
		;
		if ($context->isActiveSprint())
		{
			$query
				->registerRuntimeField(
					new Reference(
						'TASK',
						TaskTable::getEntity(),
						Join::on('this.TASK_ID', 'ref.ID'),
					),
				)
				->where('TASK.GROUP_ID', $context->groupId)
			;
		}

		$rows = $query->fetchAll();

		return array_map('intval', array_column($rows, 'TASK_ID'));
	}

	/**
	 * @return array<int, int>
	 */
	private function getProjectTaskIdsPage(
		StageBoardContext $context,
		int $stageId,
		int $offset,
		int $limit,
	): array
	{
		$context->applyStagesWorkMode();
		$taskStageId = StagesTable::getStageIdByCode($stageId, $context->stagesEntityId);
		$taskStageIds = array_values(array_filter(array_map('intval', (array)$taskStageId), static fn (int $id) => $id >= 0));
		if ($taskStageIds === [])
		{
			return [];
		}

		$query = TaskTable::query()
			->setSelect(['ID'])
			->where('GROUP_ID', $context->groupId)
			->setOrder(['ID' => 'ASC'])
			->setOffset($offset)
			->setLimit($limit)
		;
		count($taskStageIds) === 1
			? $query->where('STAGE_ID', $taskStageIds[0])
			: $query->whereIn('STAGE_ID', $taskStageIds);

		return array_map('intval', array_column($query->fetchAll(), 'ID'));
	}

	/**
	 * Reads the stage relations of the given tasks that belong to this board only.
	 *
	 * @return array<int, array<int, array>> task id => relation rows
	 */
	public function getByTaskIds(array $taskIds, StageBoardContext $context): array
	{
		$taskIds = array_values(array_filter(array_unique(array_map('intval', $taskIds))));
		$workMode = $context->getStageRelationWorkMode();
		if (empty($taskIds) || $workMode === null)
		{
			return [];
		}

		$relationsByTaskId = [];
		$relations = TaskStageTable::query()
			->setSelect(['ID', 'TASK_ID', 'STAGE_ID'])
			->whereIn('TASK_ID', $taskIds)
			->where('STAGE.ENTITY_TYPE', $workMode)
			->where('STAGE.ENTITY_ID', $context->stagesEntityId)
			->exec()
		;
		while ($relation = $relations->fetch())
		{
			$relationsByTaskId[(int)$relation['TASK_ID']][] = $relation;
		}

		return $relationsByTaskId;
	}
}
