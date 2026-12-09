<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group\Selection;

use Bitrix\Tasks\Provider\Query\TaskQuery;
use Bitrix\Tasks\Provider\TaskList;

abstract class StageSelectionResolver
{
	/**
	 * Resolves one page of readable task identifiers from a validated stage selection.
	 *
	 * @param int $userId
	 * @param TaskSelection $selection
	 * @param int $lastTaskId
	 * @param int $limit
	 * @return StageSelectionPage
	 */
	abstract public function resolvePage(
		int $userId,
		TaskSelection $selection,
		int $lastTaskId = 0,
		int $limit = 50,
	): StageSelectionPage;

	/**
	 * @param int[] $taskIds
	 * @return int[]
	 */
	protected function filterReadableTaskIds(int $userId, array $taskIds): array
	{
		if ($userId <= 0 || empty($taskIds))
		{
			return [];
		}

		$query = (new TaskQuery($userId))
			->setSelect(['ID'])
			->setWhere(['ID' => $taskIds])
			->setLimit(count($taskIds))
		;
		$readableTaskIds = array_fill_keys(
			array_map(
				'intval',
				array_column((new TaskList())->getList($query), 'ID'),
			),
			true,
		);

		return array_values(array_filter(
			$taskIds,
			static fn (int $taskId): bool => isset($readableTaskIds[$taskId]),
		));
	}
}
