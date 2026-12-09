<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Kanban;

use Bitrix\Tasks\Control\Group\StageBoardContext;
use Bitrix\Tasks\Provider\Query\PersonalKanbanUnplannedFilter;
use Bitrix\Tasks\Provider\Query\TaskFilterBuilder;

final class TaskStageSelectionFilter
{
	/**
	 * Normalizes the common board filter used by card queries, counters and stage selection.
	 *
	 * @param array $filter
	 * @param StageBoardContext $context
	 * @return array
	 */
	public function buildBoardFilter(array $filter, StageBoardContext $context): array
	{
		if ($context->groupId > 0)
		{
			$filter['GROUP_ID'] = $context->groupId;
			unset($filter['MEMBER']);
		}
		elseif (!$context->isPersonal() && !$context->isTimeline())
		{
			$filter['GROUP_ID'] = 0;
		}

		$filter['CHECK_PERMISSIONS'] = 'Y';
		$filter['ONLY_ROOT_TASKS'] = 'N';

		return $filter;
	}

	/**
	 * Adds the canonical condition of one project or personal kanban stage.
	 *
	 * @param array $filter
	 * @param StageBoardContext $context
	 * @param array<int, array> $stages
	 * @param int $stageId
	 * @param int $parentTaskId
	 * @return array
	 */
	public function buildStageFilter(
		array $filter,
		StageBoardContext $context,
		array $stages,
		int $stageId,
		int $parentTaskId = 0,
	): array
	{
		$stage = $stages[$stageId] ?? null;
		if (!is_array($stage))
		{
			$filter['ID'] = 0;

			return $filter;
		}

		if ($parentTaskId > 0)
		{
			$filter['PARENT_ID'] = $parentTaskId;
		}

		if ($context->isPersonal())
		{
			if (($stage['SYSTEM_TYPE'] ?? '') === StagesTable::SYS_TYPE_NEW)
			{
				return $this->buildPersonalUnplannedFilter($filter, $stageId, array_keys($stages));
			}

			$filter['STAGES_ID'] = $stageId;

			return $filter;
		}
		if ($context->isActiveSprint())
		{
			$context->applyStagesWorkMode();
			$filter['STAGES_ID'] = $stageId;

			return $filter;
		}

		if ($context->isGroupBoard())
		{
			$context->applyStagesWorkMode();
			$filter['STAGE_ID'] = StagesTable::getStageIdByCode($stageId, $context->stagesEntityId);
		}

		return $filter;
	}

	/**
	 * Builds the personal NEW column from tasks linked to it and tasks without an owner-stage relation.
	 *
	 * @param array $filter
	 * @param int $newStageId
	 * @param array<int, int|string> $ownerStageIds
	 * @return array
	 */
	public function buildPersonalUnplannedFilter(
		array $filter,
		int $newStageId,
		array $ownerStageIds,
	): array
	{
		$stageFilters = [
			$filter['::SUBFILTER-STAGE_ID']['STAGE_ID'] ?? [],
			$filter['STAGE_ID'] ?? [],
			$filter['STAGES_ID'] ?? [],
		];
		foreach ($stageFilters as $stageFilter)
		{
			$filteredStageIds = array_map('intval', (array)$stageFilter);
			if ($filteredStageIds && !in_array($newStageId, $filteredStageIds, true))
			{
				$filter['ID'] = 0;

				break;
			}
		}

		unset(
			$filter['::SUBFILTER-STAGE_ID'],
			$filter['STAGE_ID'],
			$filter['STAGES_ID'],
		);
		$filter[TaskFilterBuilder::FILTER_PERSONAL_KANBAN_UNPLANNED] = new PersonalKanbanUnplannedFilter(
			newStageId: $newStageId,
			ownerStageIds: $ownerStageIds,
		);

		return $filter;
	}
}
