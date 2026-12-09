<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

/**
 * One approval task handed to the automation: which task, of which process and for whom.
 *
 * The message carries identifiers and nothing else. Everything the rules decide by - the feature flag,
 * the personal switch, the sets of the employee, the document - is read again by the receiver, because
 * the message waits in the queue and the portal does not stand still while it waits.
 *
 * The executors travel with the message instead of being read off the task: the task is disposed of for
 * each of them separately, and the ones the task was created for are the only ones the automation acts
 * for - a task that reached somebody later, by a delegation or a substitution, is left to that person.
 */
class ApprovalTaskMessage extends AbstractMessage
{
	/** @param int[] $userIds executors the task was created for */
	public function __construct(
		public readonly int $taskId,
		public readonly string $workflowId,
		public readonly array $userIds,
	)
	{
	}

	public function jsonSerialize(): array
	{
		return [
			'taskId' => $this->taskId,
			'workflowId' => $this->workflowId,
			'userIds' => $this->userIds,
		];
	}
}
