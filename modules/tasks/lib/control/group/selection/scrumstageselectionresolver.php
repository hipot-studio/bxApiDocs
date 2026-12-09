<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Tasks\Control\Group\Stage\StageRelationRepository;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Integration\SocialNetwork\Group;
use Bitrix\Tasks\Kanban\TaskStageSelectionFilter;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\TaskList;
use Bitrix\Tasks\Scrum\Form\EntityForm;
use Bitrix\Tasks\Scrum\Internal\EntityTable;

class ScrumStageSelectionResolver extends StageSelectionResolver
{
	private const MAX_PAGE_SIZE = 50;

	public function __construct(
		private readonly TaskStageSelectionFilter $filterBuilder = new TaskStageSelectionFilter(),
		private readonly StageRelationRepository $stageRelationRepository = new StageRelationRepository(),
	)
	{
	}

	public function resolvePage(
		int $userId,
		TaskSelection $selection,
		int $lastTaskId = 0,
		int $limit = self::MAX_PAGE_SIZE,
	): StageSelectionPage
	{
		$context = $selection->boardContext;
		if (
			$userId <= 0
			|| $lastTaskId < 0
			|| $limit <= 0
			|| !$selection->isStage()
			|| $selection->sourceStageId <= 0
			|| $context === null
			|| !$context->isActiveSprint()
			|| !$context->isValidForStageSelection()
			|| !$this->canReadGroupTasks($userId, $context->groupId)
			|| !$this->isActiveSprint($context)
		)
		{
			return new StageSelectionPage([]);
		}
		if ($selection->purpose === TaskSelection::PURPOSE_DELETE_STAGE)
		{
			return $this->resolveDeleteStagePage($userId, $selection, $lastTaskId, $limit);
		}
		if ($selection->purpose !== TaskSelection::PURPOSE_GROUP_ACTION)
		{
			return new StageSelectionPage([]);
		}

		$filter = $this->filterBuilder->buildBoardFilter(
			$this->getCurrentFilter($userId, $context),
			$context,
		);
		$filter = $this->filterBuilder->buildStageFilter(
			$filter,
			$context,
			$context->getStages(),
			$selection->sourceStageId,
			$selection->parentTaskId,
		);
		if ($lastTaskId > 0)
		{
			$filter['>ID'] = $lastTaskId;
		}

		$pageSize = min($limit, self::MAX_PAGE_SIZE);
		$query = (new TaskQuery($userId))
			->setSelect(['ID'])
			->setWhere($filter)
			->setOrder(['ID' => 'ASC'])
			->setLimit($pageSize + 1)
		;
		$taskIds = array_map(
			'intval',
			array_column((new TaskList())->getList($query), 'ID'),
		);
		$hasNextPage = count($taskIds) > $pageSize;
		if ($hasNextPage)
		{
			array_pop($taskIds);
		}

		return new StageSelectionPage(
			$taskIds,
			$hasNextPage ? (int)end($taskIds) : null,
		);
	}

	protected function getCurrentFilter(int $userId, StageBoardContext $context): array
	{
		return Filter::getInstance($userId, $context->groupId)->process();
	}

	protected function isActiveSprint(StageBoardContext $context): bool
	{
		$row = EntityTable::query()
			->setSelect(['ID'])
			->where('ID', $context->sprintId)
			->where('GROUP_ID', $context->groupId)
			->where('ENTITY_TYPE', EntityForm::SPRINT_TYPE)
			->where('STATUS', EntityForm::SPRINT_ACTIVE)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	protected function canReadGroupTasks(int $userId, int $groupId): bool
	{
		return Group::can($groupId, Group::ACTION_VIEW_ALL_TASKS, $userId)
			|| Group::can($groupId, Group::ACTION_VIEW_OWN_TASKS, $userId);
	}

	private function resolveDeleteStagePage(
		int $userId,
		TaskSelection $selection,
		int $lastTaskId,
		int $limit,
	): StageSelectionPage
	{
		$context = $selection->boardContext;
		if ($context === null)
		{
			return new StageSelectionPage([]);
		}

		$pageSize = min($limit, self::MAX_PAGE_SIZE);
		$taskIds = $this->stageRelationRepository->getTaskIdsPage(
			$context,
			$selection->sourceStageId,
			$lastTaskId,
			$pageSize,
		);
		$readableTaskIds = $this->filterReadableTaskIds($userId, $taskIds);
		$nextTaskId = count($taskIds) === $pageSize ? $lastTaskId + count($taskIds) : null;

		return new StageSelectionPage(
			$readableTaskIds,
			$nextTaskId,
			count($taskIds) - count($readableTaskIds),
		);
	}
}
