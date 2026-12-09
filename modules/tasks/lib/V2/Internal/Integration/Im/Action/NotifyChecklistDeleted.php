<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im\Action;

use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Integration\Im\MessageSenderInterface;

#[Recipients(creator: false, responsible: true, accomplices: true, auditors: false)]
class NotifyChecklistDeleted extends AbstractNotify
{
	public function __construct(
		private readonly Entity\Task $task,
		MessageSenderInterface $sender,
		protected readonly ?Entity\User $triggeredBy = null,
		private readonly string $checklistName = '',
	)
	{
		$sender->sendMessage(task: $task, notification: $this);
	}

	public function getMessageCode(): string
	{
		return match ($this->triggeredBy?->getGender()) {
			Entity\User\Gender::Male   => 'TASKS_IM_CHECKLIST_DELETED_M',
			Entity\User\Gender::Female => 'TASKS_IM_CHECKLIST_DELETED_F',
			default                    => 'TASKS_IM_CHECKLIST_DELETED_M',
		};
	}

	public function getMessageData(): array
	{
		$titlePresenter = new ChecklistTitlePresenter(
			bbCodeFormatter: new ChecklistTitleBbCodeFormatter(
				preserveVisibleDelimiters: true,
				decodeStoredDelimiters: true,
			),
		);

		return [
			'#USER#' => $this->formatUser($this->triggeredBy),
			'#CHECKLIST_NAME#' => $titlePresenter->toNonClickablePlainText($this->checklistName),
		];
	}
}
