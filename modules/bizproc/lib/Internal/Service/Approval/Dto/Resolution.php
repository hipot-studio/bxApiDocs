<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Dto;

/**
 * What one stage of a run of the rules came to. Three answers, and the stage does something different
 * with each of them, plus the answers of the model the walk collected on its way.
 *
 * An outcome is applied - the journal, then the task service. An interruption means a question of the
 * model is on its way: the stage takes the wait of it and ends, and the task goes on waiting for the
 * person until the answer brings the run back. Neither means the rules had nothing to say about this
 * task, and it is left to the person for good.
 *
 * The last two are kept apart because "no outcome" ends the run for this performer while an
 * interruption does not, and a single null would make the stage treat one for the other.
 *
 * A run halted on a condition that had no answer gives the outcome "leave this one to me" of the rule it
 * halted on, and the failure that halted it goes with it, for the journal and the log.
 */
final class Resolution
{
	/**
	 * @param array<string, bool|null> $answers the verdicts that came back within this very stage - the
	 *        cache of the engine, a model of a box - by the print of their question. They are answers
	 *        like the ones a callback brings, so an interrupted run has to keep them: without that the
	 *        next stage asks the same question again, at the price of a call (ADR, "Состояние разбора").
	 */
	private function __construct(
		public readonly ?Outcome $outcome = null,
		public readonly ?PendingQuestion $pending = null,
		public readonly array $answers = [],
		public readonly ?string $failure = null,
	)
	{
	}

	/**
	 * @param array<string, bool|null> $answers
	 */
	public static function outcome(Outcome $outcome, array $answers = []): self
	{
		return new self(outcome: $outcome, answers: $answers);
	}

	/**
	 * The run stopped on an AI condition whose question the queue of the module ai accepted.
	 *
	 * @param array<string, bool|null> $answers
	 */
	public static function interrupted(PendingQuestion $question, array $answers = []): self
	{
		return new self(pending: $question, answers: $answers);
	}

	/**
	 * @param array<string, bool|null> $answers
	 */
	public static function halted(Outcome $manual, string $failure, array $answers = []): self
	{
		return new self(outcome: $manual, answers: $answers, failure: $failure);
	}

	/**
	 * @param array<string, bool|null> $answers
	 */
	public static function none(array $answers = []): self
	{
		return new self(answers: $answers);
	}
}
