<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im\Action;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Im\MessageSenderInterface;

/**
 * Summary of the links the server released by its own default while a checklist was being re-saved: the items are
 * gone, their derived tasks live on. One message per operation, however many items it took.
 */
#[Recipients(creator: true, responsible: true, accomplices: true, auditors: true)]
class NotifyCheckListTaskLinksRemoved extends AbstractNotify
{
	public function __construct(
		private readonly Entity\Task $task,
		MessageSenderInterface $sender,
		protected readonly ?Entity\User $triggeredBy = null,
		private readonly int $itemsCount = 1,
	)
	{
		$sender->sendMessage(task: $task, notification: $this);
	}

	public function toString(): string
	{
		return $this->toPluralString($this->itemsCount);
	}

	public function getMessageCode(): string
	{
		return match ($this->triggeredBy?->getGender()) {
			Entity\User\Gender::Female => 'TASKS_IM_CHECKLIST_TASK_LINKS_REMOVED_F',
			default                    => 'TASKS_IM_CHECKLIST_TASK_LINKS_REMOVED_M',
		};
	}

	public function getMessageData(): array
	{
		return [
			'#USER#' => $this->formatUser($this->triggeredBy),
			'#ITEM_COUNT#' => $this->itemsCount,
		];
	}
}
