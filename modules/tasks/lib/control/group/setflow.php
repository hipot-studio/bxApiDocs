<?php

namespace Bitrix\Tasks\Control\Group;

class SetFlow
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	public function runBatch(int $userId, array $taskIds, int $flowId): array
	{
		$result = [];
		$control = $this->taskControlFactory->create($userId)->useConsistency();

		foreach ($taskIds as $id)
		{
			$result[] = [
				$control->update($id, [
					'FLOW_ID' => $flowId,
				]),
				'taskId' => $id,
			];
		}

		return $result;
	}
}
