<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

use Bitrix\Main\Type\DateTime;

/**
 * What a run of the approval rules interrupted on an AI condition left behind: the performers it has not
 * passed yet, the one it stands on, the answers it already has, what it spent on the model and the
 * question it is waiting for.
 *
 * An answer is kept by the fingerprint of the question it answers and not by the rule that asked it, so
 * it survives an edit of the set between the stages and a changed question is asked anew. An answer
 * carrying no verdict is an answer all the same: {@see self::hasAnswer()} tells it from a question that
 * was never answered, and without that difference the next stage would ask the same question again.
 *
 * The position in the chain of the rules is absent on purpose - a resumed run walks the chain anew.
 */
final class TaskState
{
	/**
	 * @param int[] $performers the performers the run has not passed yet, the first of them the pending one
	 * @param array<string, bool|null> $answers verdicts by the fingerprint of their question
	 * @param string|null $pendingFingerprint the print of the question the expected hash was sent with:
	 *        the callback of the queue knows the hash and has to learn the question from the row
	 */
	public function __construct(
		public readonly int $taskId,
		public readonly string $workflowId,
		public readonly array $performers,
		public readonly ?int $pendingUserId,
		public readonly array $answers = [],
		public readonly int $aiCalls = 0,
		public readonly ?string $expectedHash = null,
		public readonly ?DateTime $waitUntil = null,
		public readonly ?string $pendingFingerprint = null,
	)
	{
	}

	public function hasAnswer(string $fingerprint): bool
	{
		return array_key_exists($fingerprint, $this->answers);
	}

	/** Whether the run has any answer at all: a state with none can answer no question of any rule. */
	public function hasAnswers(): bool
	{
		return $this->answers !== [];
	}

	public function answer(string $fingerprint): ?bool
	{
		return $this->answers[$fingerprint] ?? null;
	}

	public function isWaiting(): bool
	{
		return $this->expectedHash !== null;
	}
}
