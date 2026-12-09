<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Stage;

use Bitrix\Tasks\Integration\SocialNetwork;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Kanban\StagesTable;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\TaskList;

/**
 * Resolves which of the requested tasks are actually shown on the board and in which column.
 * Tasks unreadable for the acting user or absent from the board are dropped here, so the mover
 * never writes to a task the user does not see on this board.
 */
class BoardTaskResolver
{
	public function __construct(
		private readonly int $userId,
		private readonly StageBoardContext $context,
		private readonly StageRelationRepository $relationRepository = new StageRelationRepository(),
	)
	{
	}

	/**
	 * @param array<int, array>|null $stages stage id => stage row, read from the board when omitted
	 */
	public function resolve(array $taskIds, ?array $stages = null): BoardSnapshot
	{
		$stages ??= $this->context->getStages();
		$taskIds = array_values(array_filter(array_unique(array_map('intval', $taskIds))));
		if (empty($taskIds) || empty($stages))
		{
			return new BoardSnapshot($stages, [], [], []);
		}

		$rows = $this->readTasks($taskIds);
		$relations = $this->context->usesStageRelations()
			? $this->relationRepository->getByTaskIds(array_keys($rows), $this->context)
			: []
		;
		$newStageId = $this->getNewStageId($stages);

		$tasks = [];
		foreach ($taskIds as $taskId)
		{
			$row = $rows[$taskId] ?? null;
			if ($row === null)
			{
				continue;
			}

			$columnId = $this->resolveColumnId($row, $stages, $relations[$taskId] ?? [], $newStageId);
			if ($columnId === null)
			{
				continue;
			}

			$tasks[$taskId] = new BoardTask(
				$taskId,
				$columnId,
				(int)($row['CREATED_BY'] ?? 0),
				(int)($row['RESPONSIBLE_ID'] ?? 0),
				(int)($row['STATUS'] ?? 0),
			);
		}

		return new BoardSnapshot(
			$stages,
			$tasks,
			array_intersect_key($relations, $tasks),
			$this->resolveMembers($tasks),
		);
	}

	/**
	 * @param array<int, BoardTask> $tasks
	 * @return array<int, array> task id => realtime update recipients
	 */
	public function resolveMembers(array $tasks): array
	{
		if (empty($tasks))
		{
			return [];
		}

		$membersByTaskId = [];
		foreach ($tasks as $task)
		{
			$membersByTaskId[$task->taskId] = [$task->authorId, $task->responsibleId];
		}

		$members = \CTaskMembers::getList([], ['TASK_ID' => array_keys($membersByTaskId)]);
		while ($member = $members->fetch())
		{
			$taskId = (int)$member['TASK_ID'];
			if (isset($membersByTaskId[$taskId]))
			{
				$membersByTaskId[$taskId][] = $member['USER_ID'];
			}
		}

		if ($this->context->groupId > 0)
		{
			$groupMembers = SocialNetwork\User::getUsersCanPerformOperation(
				$this->context->groupId,
				'view_all',
			);
			foreach ($membersByTaskId as $taskId => $taskMembers)
			{
				$membersByTaskId[$taskId] = array_unique(array_merge($taskMembers, $groupMembers));
			}
		}

		return $membersByTaskId;
	}

	protected function readTasks(array $taskIds): array
	{
		$filter = ['ID' => $taskIds];
		if ($this->context->isGroupBoard() && $this->context->groupId > 0)
		{
			// a group board shows the tasks of its own group only
			$filter['GROUP_ID'] = $this->context->groupId;
		}

		$query = (new TaskQuery($this->userId))
			->setSelect(['ID', 'CREATED_BY', 'RESPONSIBLE_ID', 'STAGE_ID', 'STATUS'])
			->setWhere($filter)
			->setOrder(['ID' => 'ASC'])
			->setLimit(count($taskIds))
		;

		$rows = [];
		foreach ((new TaskList())->getList($query) as $row)
		{
			$rows[(int)$row['ID']] = $row;
		}

		return $rows;
	}

	private function resolveColumnId(
		array $row,
		array $stages,
		array $relations,
		?int $newStageId,
	): ?int
	{
		if ($this->context->isTimeline())
		{
			// a timeline column is computed from dates and is never stored on the card
			return 0;
		}

		if ($this->context->usesStageRelations())
		{
			foreach ($relations as $relation)
			{
				$stageId = (int)$relation['STAGE_ID'];
				if (isset($stages[$stageId]))
				{
					return $stageId;
				}
			}

			// a personal board shows an unplanned task in its NEW column, a sprint board does not show it at all
			return $this->context->isPersonal() ? $newStageId : null;
		}

		$stageId = (int)($row['STAGE_ID'] ?? 0);
		if (isset($stages[$stageId]))
		{
			return $stageId;
		}

		// a card without a stage of this board belongs to its NEW column, as StagesTable::getStageIdByCode says
		return $stageId === 0 ? $newStageId : null;
	}

	private function getNewStageId(array $stages): ?int
	{
		foreach ($stages as $stage)
		{
			if (($stage['SYSTEM_TYPE'] ?? '') === StagesTable::SYS_TYPE_NEW)
			{
				return (int)$stage['ID'];
			}
		}

		return null;
	}
}
