<?php

namespace Bitrix\Tasks\Control\Group;

class SetGroup
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	public function runBatch(int $userId, array $taskIds, int $groupId): array
	{
		$result = [];
		$control = $this->taskControlFactory->create($userId)->useConsistency();

		foreach ($taskIds as $id)
		{
			$result[] = [
				$control->update($id, [
					'GROUP_ID' => $groupId,
				]),
				'taskId' => $id,
			];
		}

		return $result;
	}
}
