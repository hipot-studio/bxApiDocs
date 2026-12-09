<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * The question a run stopped on: everything the stage needs to wait for its answer and to tell, once the
 * answer arrives, which question it answers.
 *
 * The print goes with it because that is what the answer is kept by: not the rule that asked, which may
 * be edited before the next stage, but the question that was sent and the slice it was sent with
 * (ADR, "Состояние разбора"). The hash goes with it because that is what the answer comes back with -
 * the callback of the queue of the module ai knows the job and nothing else. The rule and the set are
 * here for the journal and the diagnostics, and not for the continuation - a resumed run walks the chain
 * anew.
 */
final class PendingQuestion
{
	/**
	 * @param array<int, array{id: string, name: string, value: string}> $slice the fields the question
	 *        was sent with
	 * @param string $hash the job of the queue of the module ai the answer will arrive with; empty for
	 *        a question that never reached the queue
	 */
	public function __construct(
		public readonly string $fingerprint,
		public readonly string $question,
		public readonly array $slice,
		public readonly int $setId,
		public readonly int $ruleId,
		public readonly int $userId,
		public readonly string $hash = '',
	)
	{
	}
}
