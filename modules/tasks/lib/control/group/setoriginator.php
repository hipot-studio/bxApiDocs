<?php

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Event\Task\OnCreatorUpdatedEvent;
use Bitrix\Tasks\V2\Internal\EventDispatcher\EventDispatcher;
use Bitrix\Tasks\V2\Internal\Repository\TaskRepositoryInterface;

class SetOriginator
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	public function runBatch(int $userId, array $taskIds, int $originatorId): array
	{
		$result = [];
		$control = $this->taskControlFactory->create($userId)->useConsistency();

		$fields = ['CREATED_BY' => $originatorId];

		foreach ($taskIds as $id)
		{
			$result[] = [
				$control->update($id, $fields),
				'taskId' => $id,
			];
		}

		return $result;
	}
}
