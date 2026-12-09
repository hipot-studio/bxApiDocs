<?php

namespace Bitrix\Tasks\Control\Group;

class SetDeadline
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	public function runBatch(int $userId, array $taskIds, string $deadline): array
	{
		$result = [];
		$control = $this->taskControlFactory->create($userId)->useConsistency();

		foreach ($taskIds as $id)
		{
			$result[] = [
				$control->update($id, [
					'DEADLINE' => $deadline,
				]),
				'taskId' => $id,
			];
		}

		return $result;
	}
}
