<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\CheckList\TaskLink;

use Bitrix\Main\Error;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkService;
use Bitrix\Tasks\V2\Internal\Service\Consistency\ConsistencyResolverInterface;

class CreateTaskFromItemHandler
{
	public function __construct(
		private readonly TaskLinkService $taskLinkService,
		private readonly ConsistencyResolverInterface $consistencyResolver,
	)
	{
	}

	public function __invoke(CreateTaskFromItemCommand $command): Result
	{
		try
		{
			return $this->consistencyResolver->resolve('checklist.link.create')->wrap(
				fn (): Result => $this->taskLinkService->createTaskFromItem(
					itemId: $command->itemId,
					userId: $command->createdBy,
					draft: $command->task,
				),
			);
		}
		catch (TaskLinkException $e)
		{
			if (!$e->isItemAlreadyLinked())
			{
				throw $e;
			}

			return (new Result())->addError($this->lostRaceError($e));
		}
	}

	private function lostRaceError(TaskLinkException $e): Error
	{
		return new Error($e->getMessage(), TaskLinkException::CODE_ITEM_ALREADY_LINKED);
	}
}
