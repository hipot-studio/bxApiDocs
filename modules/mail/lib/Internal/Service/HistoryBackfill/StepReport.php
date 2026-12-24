<?php

declare(strict_types=1);

namespace Bitrix\Mail\Internal\Service\HistoryBackfill;

/**
 * What one step of a history stepper did: the numbers of the journal and of the stepper state, and what the
 * runner does next.
 */
final class StepReport
{
	/** The pass goes on: the next step after the pause. */
	public const STATUS_RUNNING = 'running';
	/** The pass is over, the agent stays and checks the portal hourly. */
	public const STATUS_FINISHED = 'finished';
	/** The pass is over for good: the agent and the saved state are removed. */
	public const STATUS_DONE = 'done';

	/**
	 * @param int $rows rows written by the step
	 * @param int $read letters read by the step
	 * @param float $duration seconds; the runner measures it
	 * @param bool $oversized the step wrote an indivisible component above the limits
	 * @param int $failed letters the step failed to process
	 * @param string|null $stage stage of the pass, kept in the stepper state when not null
	 * @param string|null $error what broke the step off, without anything of the letters; the runner pauses
	 *     the pass for at least an hour after it
	 */
	public function __construct(
		public readonly int $rows = 0,
		public readonly int $read = 0,
		public readonly float $duration = 0.0,
		public readonly bool $oversized = false,
		public readonly int $failed = 0,
		public readonly string $status = self::STATUS_RUNNING,
		public readonly ?string $stage = null,
		public readonly ?string $error = null,
	)
	{
	}

	public function withDuration(float $duration): self
	{
		return new self(
			rows: $this->rows,
			read: $this->read,
			duration: $duration,
			oversized: $this->oversized,
			failed: $this->failed,
			status: $this->status,
			stage: $this->stage,
			error: $this->error,
		);
	}

	/** What a step that broke off reports: the class of the error and where it was thrown, not its message. */
	public static function describeError(\Throwable $error): string
	{
		return $error::class . ' (' . $error->getCode() . ')'
			. ' at ' . basename($error->getFile()) . ':' . $error->getLine()
		;
	}
}
