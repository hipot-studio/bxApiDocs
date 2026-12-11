<?php

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Tasks\Control\Exception\TaskUpdateException;
use Bitrix\Tasks\Control\Handler\Exception\TaskDateOutOfProjectRangeException;
use Bitrix\Tasks\Util\Result;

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
			$taskResult = new Result();
			try
			{
				$control->update($id, ['DEADLINE' => $deadline]);
			}
			catch (TaskUpdateException $exception)
			{
				if (!($exception->getPrevious() instanceof TaskDateOutOfProjectRangeException))
				{
					throw $exception;
				}

				$taskResult->addError($exception->getCode(), $exception->getMessage());
			}

			$result[] = [
				$taskResult,
				'taskId' => $id,
			];
		}

		return $result;
	}
}
