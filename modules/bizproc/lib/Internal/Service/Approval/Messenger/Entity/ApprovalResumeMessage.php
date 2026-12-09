<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

/**
 * The answer of the model arrived: the run of the rules interrupted on a question goes on.
 *
 * The message carries no verdict. The answer is already written into the state of the task by the
 * handler of the callback, and only the write that changed the row put this message into the queue - so
 * a second callback, a failure following a success and the watchdog following both bring the run back no
 * second time (ADR, "Повторы и опоздания").
 *
 * The hash travels along for the diagnostics and for nothing else: a stage takes the answers it needs
 * out of the state and walks the chain of the sets anew.
 */
class ApprovalResumeMessage extends AbstractMessage
{
	public function __construct(
		public readonly int $taskId,
		public readonly string $workflowId,
		public readonly int $userId,
		public readonly string $hash,
	)
	{
	}

	public function jsonSerialize(): array
	{
		return [
			'taskId' => $this->taskId,
			'workflowId' => $this->workflowId,
			'userId' => $this->userId,
			'hash' => $this->hash,
		];
	}
}
