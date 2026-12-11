<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Im\Action;

use Bitrix\Tasks\V2\Internal\Entity;

#[Recipients(creator: true, responsible: true, accomplices: true, auditors: false)]
class NotifyDeadlineRemoved extends AbstractNotify
{
	public function __construct(
		private readonly ChatActionLinkService $chatActionLinkService,
		private readonly Entity\Task $task,
		protected readonly ?Entity\User $triggeredBy = null,
		private readonly bool $isReasonRequired = false,
	)
	{
	}

	public function getMessageCode(): string
	{
		$messageKey = $this->isReasonRequired ? '_REASON' : '';

		return match ($this->triggeredBy?->getGender())
		{
			Entity\User\Gender::Female => 'TASKS_IM_TASK_DEADLINE_REMOVED' . $messageKey . '_F_MSGVER_2',
			default => 'TASKS_IM_TASK_DEADLINE_REMOVED' . $messageKey . '_M_MSGVER_2',
		};
	}

	public function getMessageData(): array
	{
		$changeDeadlineLink = $this->chatActionLinkService->get(
			task: $this->task,
			userId: (int)$this->triggeredBy?->id,
			action: ChatAction::ChangeDeadline,
		);

		return [
			'#USER#' => $this->formatUser($this->triggeredBy),
			'#CHANGE_DEADLINE_URL#' => $changeDeadlineLink,
			'#REASON#' => $this->isReasonRequired ? $this->task->deadlineChangeReason : '',
		];
	}
}
