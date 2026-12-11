<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\Task\Action\Add;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\TaskLinkException;
use Bitrix\Tasks\V2\Internal\Service\CheckList\TaskLink\TaskLinkService;
use Bitrix\Tasks\V2\Internal\Service\Task\Action\Add\Trait\ConfigTrait;
use Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add\CheckListLinkContext;
use Bitrix\Tasks\V2\Internal\Service\Task\Prepare\Add\CheckListLinkRefusedException;

/**
 * Binds the item to the task just born of it. The row itself, the refusal of an item that is already taken and
 * the mark of the feature belong to the service of the link; the step knows nothing else of it.
 *
 * The step writes and does not announce. Both announcements a new link owes the portal — the card of the source
 * task and its chat — leave in a background job, and a queued job outlives a rollback the task does not, so they
 * are handed over to `AddTaskService` and made once the transaction is over.
 *
 * The write itself stays here, early: the row of the link belongs to the same transaction as the task, and a
 * race lost on the uniqueness of the item costs less before the chat of the new task exists than after. Such a
 * race is told in the language of the creation it stops, with the code and the text of the refusal unchanged:
 * it is a refusal of the add path and not a failure of it. Nothing is swallowed — on the web the transaction of
 * the creation takes the task back with the refusal, so an item never gives birth to a task bound to nothing.
 */
class LinkCheckListItem
{
	use ConfigTrait;

	/**
	 * @throws CheckListLinkRefusedException the item was taken while this very task was being written
	 * @throws TaskLinkException the storage refused the link for any other reason
	 */
	public function __invoke(array $fields, CheckListLinkContext $context): void
	{
		try
		{
			$this->taskLinkService()->addLink(
				(int)$context->link->itemId,
				(int)($fields['ID'] ?? 0),
				(int)$context->link->sourceTaskId,
				(int)$context->link->createdBy,
			);
		}
		catch (TaskLinkException $exception)
		{
			if (!$exception->isItemAlreadyLinked())
			{
				throw $exception;
			}

			throw CheckListLinkRefusedException::itemAlreadyLinked($exception);
		}

		$this->config->getRuntime()->setCheckListLinkAnnouncement($context);
	}

	private function taskLinkService(): TaskLinkService
	{
		return Container::getInstance()->get(TaskLinkService::class);
	}
}
