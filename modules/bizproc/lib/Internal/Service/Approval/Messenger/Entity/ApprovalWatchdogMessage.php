<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Messenger\Entity;

use Bitrix\Main\Messenger\Entity\AbstractMessage;

/**
 * The deadline of an interrupted run, sent into the same queue with a delay so that the queue itself
 * keeps the time.
 *
 * The state of the task is watched by bizproc and by nobody else: the module ai reports the fate of its
 * job, but a path that goes silent altogether reports nothing at all. The delay outlives the longest
 * life a job of that queue can have, so the watchdog only ever wakes up where the answer was never going
 * to come (ADR, "Когда вердикт не приходит").
 *
 * The hash is the precondition of everything the watchdog does: it steps away from the performer only
 * while the row still waits for this very answer, so a verdict that arrived in time is left alone.
 */
class ApprovalWatchdogMessage extends AbstractMessage
{
	public function __construct(
		public readonly int $taskId,
		public readonly int $userId,
		public readonly string $hash,
	)
	{
	}

	public function jsonSerialize(): array
	{
		return [
			'taskId' => $this->taskId,
			'userId' => $this->userId,
			'hash' => $this->hash,
		];
	}
}
