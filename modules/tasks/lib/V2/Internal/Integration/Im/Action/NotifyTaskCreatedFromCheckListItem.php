<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im\Action;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Im\MessageSenderInterface;
use Bitrix\Tasks\V2\Internal\Service\Link\LinkService;

/**
 * A task was created from a checklist item of this task.
 *
 * The message leads both ways. The link of the item opens the card and highlights the item where it is read, in
 * the card itself, without the sheet of checklists on top of it: the root of the checklist is the entity of the
 * action, the item itself goes into the list of children. The action of this link is its own one and not the
 * shared ShowCheckListItems, because the message about files added to an item keeps the former behaviour.
 * The link of the created task is a plain link to it, because a link carrying chat action parameters addresses
 * the checklist of the card it is clicked in and never opens another task.
 *
 * The transition is the main path of the feature, so the message keeps its links whatever the portal option about
 * clickable system messages says — exactly as the message about a created task does (AC-019, ERR-008).
 */
#[Recipients(creator: true, responsible: true, accomplices: true, auditors: true)]
class NotifyTaskCreatedFromCheckListItem extends AbstractNotify
{
	public function __construct(
		private readonly Entity\Task $task,
		MessageSenderInterface $sender,
		protected readonly ?Entity\User $triggeredBy = null,
		private readonly ChatActionLinkService $chatActionLinkService,
		private readonly LinkService $linkService,
		private readonly string $itemTitle = '',
		private readonly ?int $itemId = null,
		private readonly ?int $checkListId = null,
		private readonly ?int $createdTaskId = null,
	)
	{
		$sender->sendMessage(task: $task, notification: $this);
	}

	public function getMessageCode(): string
	{
		return match ($this->triggeredBy?->getGender()) {
			Entity\User\Gender::Female => 'TASKS_IM_CHECKLIST_ITEM_TASK_CREATED_F_MSGVER_1',
			default                    => 'TASKS_IM_CHECKLIST_ITEM_TASK_CREATED_M_MSGVER_1',
		};
	}

	public function getMessageData(): array
	{
		$actionLink = $this->chatActionLinkService->get(
			task: $this->task,
			userId: (int)$this->triggeredBy?->getId(),
			action: ChatAction::HighlightCheckListItem,
			entityId: (int)$this->checkListId,
			params: [
				ChatActionParam::ChildrenIds->value => [(int)$this->itemId],
			],
		);

		return [
			'#USER#' => $this->formatUser($this->triggeredBy),
			'#ITEM_NAME#' => $this->getChecklistTitleForActionLink($this->itemTitle),
			'#ACTION_LINK#' => $actionLink,
			'#TASK_LINK#' => $this->getCreatedTaskLink(),
		];
	}

	public function isClickable(): bool
	{
		return true;
	}

	private function getCreatedTaskLink(): string
	{
		if ((int)$this->createdTaskId <= 0)
		{
			return '';
		}

		return (string)$this->linkService->get(
			Entity\Task::mapFromId((int)$this->createdTaskId),
			(int)$this->triggeredBy?->getId(),
		);
	}
}
