<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Tasks\Internals\Registry\TaskRegistry;
use Bitrix\Tasks\Util\Result;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Update\Config\UpdateConfig;
use Bitrix\Tasks\V2\Public\Command\Task\Deadline\UpdateDeadlineCommand;
use Exception;

class RemoveDeadline
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	/**
	 * Access is checked by the caller.
	 *
	 * @param int[] $taskIds
	 */
	public function runBatch(int $userId, array $taskIds): array
	{
		$result = [];
		$taskIdsWithDeadline = $this->filterTaskIdsWithDeadline($taskIds);

		// every command below reads the parameters of its task, so the batch warms them all in one query
		Container::getInstance()->getTaskParameterRepository()->preload($taskIdsWithDeadline);

		$changeCounts = Container::getInstance()
			->getDeadlineProvider()
			->getDeadlineChangeCountBatch($userId, $taskIdsWithDeadline)
		;

		foreach ($taskIdsWithDeadline as $id)
		{
			$result[] = [
				$this->removeDeadline($userId, $id, $changeCounts[$id] ?? 0),
				'taskId' => $id,
			];
		}

		return $result;
	}

	/**
	 * There is nothing to remove from a task without a deadline, so the caller drops such tasks before the
	 * guards that report a task as unprocessed.
	 *
	 * @param int[] $taskIds
	 * @return int[]
	 */
	public function filterTaskIdsWithDeadline(array $taskIds): array
	{
		$registry = TaskRegistry::getInstance();
		$registry->load($taskIds);

		$result = [];
		foreach ($taskIds as $id)
		{
			$id = (int)$id;
			$task = $registry->getObject($id);

			if (!$task || !$task->getDeadline())
			{
				continue;
			}

			$result[] = $id;
		}

		return $result;
	}

	private function removeDeadline(int $userId, int $taskId, int $prefetchedDeadlineChangeCount): Result
	{
		$result = new Result();

		try
		{
			$commandResult = (new UpdateDeadlineCommand(
				taskId: $taskId,
				deadlineTs: 0,
				updateConfig: new UpdateConfig(
					userId: $userId,
					useConsistency: true,
					eventGuid: $this->taskControlFactory->getEventGuid(),
				),
				prefetchedDeadlineChangeCount: $prefetchedDeadlineChangeCount,
			))->run();

			foreach ($commandResult->getErrors() as $error)
			{
				$result->addError($error->getCode(), $error->getMessage());
			}
		}
		catch (Exception $exception)
		{
			// 'DUMP' makes addException() log the exception.
			$result->addException($exception, settings: ['DUMP' => true]);
		}

		return $result;
	}
}
