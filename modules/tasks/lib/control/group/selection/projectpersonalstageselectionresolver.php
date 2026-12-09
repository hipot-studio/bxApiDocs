<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Tasks\Control\Group\Stage\StageRelationRepository;
use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Helper\Filter;
use Bitrix\Tasks\Kanban\TaskStageSelectionFilter;
use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\TaskList;

class ProjectPersonalStageSelectionResolver extends StageSelectionResolver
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
			|| !$selection->isStage()
			|| $context === null
			|| (!$context->isGroupBoard() && !$context->isPersonal())
		)
		{
			return new StageSelectionPage([]);
		}

		$stages = $context->getStages();
		if (!isset($stages[$selection->sourceStageId]))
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
			$stages,
			$selection->sourceStageId,
			$selection->parentTaskId,
		);
		if ($lastTaskId > 0)
		{
			$filter['>ID'] = $lastTaskId;
		}

		$pageSize = min(max($limit, 1), self::MAX_PAGE_SIZE);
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

	private function resolveDeleteStagePage(
		int $userId,
		TaskSelection $selection,
		int $lastTaskId,
		int $limit,
	): StageSelectionPage
	{
		$context = $selection->boardContext;
		if ($context === null || $lastTaskId < 0 || $limit <= 0)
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
