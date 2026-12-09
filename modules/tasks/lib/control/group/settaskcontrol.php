<?php

namespace Bitrix\Tasks\Control\Group;

class SetTaskControl
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	public function runBatch(int $userId, array $taskIds, string $state): array
	{
		$result = [];
		$control = $this->taskControlFactory->create($userId)->useConsistency();

		foreach ($taskIds as $id)
		{
			$result[] = [
				$control->update($id, [
					'TASK_CONTROL' => $state,
				]),
				'taskId' => $id,
			];
		}

		return $result;
	}
}
