<?php

declare(strict_types=1);

namespace Bitrix\Tasks\Control\Group;

use Bitrix\Main\Error;
use Bitrix\Tasks\Control\Tag;
use Bitrix\Tasks\Internals\Log\LogFacade;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Throwable;

final class AddTag
{
	public function __construct(
		private readonly TaskControlFactory $taskControlFactory = new TaskControlFactory(),
	)
	{
	}

	/**
	 * @return list<array{0: Result, taskId: int}>
	 */
	public function runBatch(int $userId, array $taskIds, string $tagName): array
	{
		$tag = new Tag($userId);
		$results = [];
		try
		{
			$tag->preloadTaskTags($taskIds);
		}
		catch (Throwable $exception)
		{
			LogFacade::logThrowable($exception);
		}

		$control = $this->taskControlFactory->create($userId)
			->useConsistency()
			->fromGroupAction()
		;

		foreach ($taskIds as $taskId)
		{
			$taskId = (int)$taskId;
			$result = new Result();

			try
			{
				if (!$tag->isExistsByTask($taskId, $tagName))
				{
					$updated = $control->update($taskId, ['TAGS' => [...$tag->getTaskTags($taskId), $tagName]]);
					if ($updated === false)
					{
						Tag::invalidate();
						$result->addError(new Error('Task tag update failed.'));
					}
				}
			}
			catch (Throwable $exception)
			{
				Tag::invalidate();
				LogFacade::logThrowable($exception);
				$result->addError(new Error($exception->getMessage()));
			}

			$results[] = [$result, 'taskId' => $taskId];
		}

		return $results;
	}
}
