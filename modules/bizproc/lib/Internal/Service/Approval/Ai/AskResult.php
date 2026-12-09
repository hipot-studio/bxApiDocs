<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\Approval\Ai;

/**
 * What came of one question of a rule: the question was accepted by the queue and the answer will
 * arrive later, the answer is already in hand, or there is no verdict and never will be.
 *
 * The three are kept apart because the run does three different things with them. An accepted question
 * ends the stage and leaves the task waiting for the callback of the queue of the module ai; an answer
 * in hand - the cache of the engine, an engine that does not go through the queue at all - is read on
 * the spot and the run goes on; and no verdict nulls the rule that asked, whatever its logic
 * (ADR, "ИИ-условие").
 *
 * "No verdict" is not "no": a refusal, a portal without the ai module, an agreement the employee has
 * not accepted, an answer that cannot be read and the AI flag being off all mean the same thing here,
 * and none of them is an answer the model gave.
 */
final class AskResult
{
	private function __construct(
		public readonly ?string $hash,
		public readonly ?bool $verdict,
	)
	{
	}

	/**
	 * The question was accepted by the queue of the module ai, and the hash is what its answer will come
	 * back with: the run has nothing to decide by yet and stops on this condition.
	 */
	public static function queued(string $hash): self
	{
		return new self($hash, null);
	}

	/**
	 * The answer arrived within the same stage, so the run reads it and goes on. A verdict of null is an
	 * answer all the same - the model said `unknown`, or said something nobody can read - and the rule
	 * that asked gives no outcome.
	 */
	public static function verdict(?bool $verdict): self
	{
		return new self(null, $verdict);
	}

	/** The question never reached the model, or came back refused. */
	public static function none(): self
	{
		return new self(null, null);
	}

	public function isQueued(): bool
	{
		return $this->hash !== null && $this->hash !== '';
	}

	public function hasVerdict(): bool
	{
		return $this->verdict !== null;
	}
}
