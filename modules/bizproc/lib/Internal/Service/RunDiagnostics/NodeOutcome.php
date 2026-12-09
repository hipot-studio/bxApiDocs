<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\RunDiagnostics;

/**
 * Outcome of one schema node of a run, projected from the run journal.
 */
final class NodeOutcome
{
	public const STATE_COMPLETED = 'completed';
	public const STATE_SKIPPED = 'skipped';
	public const STATE_ERROR = 'error';
	/** No terminal record and no error: only the instance state can refine it. */
	public const STATE_UNKNOWN = 'unknown';

	private const STATES = [
		self::STATE_COMPLETED,
		self::STATE_SKIPPED,
		self::STATE_ERROR,
		self::STATE_UNKNOWN,
	];

	public readonly int $failedEndedAttempts;

	public readonly int $endedAttempts;

	/**
	 * @param int $attempts number of passes of the node: terminal records and the attempt with an error
	 *     that has no terminal record
	 * @param int $errorAttempts number of attempts with an error before the current one
	 * @param string|null $reason ACTION_NOTE of the Skip, Fault or Error record
	 * @param int|null $entryId journal record of the reason, the Close record for a completed node
	 * @param int|null $failedEndedAttempts number of ended attempts with an error, the last ended one included:
	 *     all of them are previous once the node runs again; null - the same as $errorAttempts
	 * @param int|null $endedAttempts number of terminal records of the node: the passes before the current one
	 *     once the node runs again; null - the same as $attempts
	 */
	public function __construct(
		public readonly string $state,
		public readonly int $attempts = 0,
		public readonly int $errorAttempts = 0,
		public readonly ?string $reason = null,
		public readonly ?int $entryId = null,
		public readonly bool $stopPoint = false,
		?int $failedEndedAttempts = null,
		?int $endedAttempts = null,
	)
	{
		$this->failedEndedAttempts = $failedEndedAttempts ?? $errorAttempts;
		$this->endedAttempts = $endedAttempts ?? $attempts;

		if (!in_array($state, self::STATES, true))
		{
			throw new \InvalidArgumentException("Unknown node outcome state: {$state}");
		}
	}

	public function withStopPoint(): self
	{
		return new self(
			$this->state,
			$this->attempts,
			$this->errorAttempts,
			$this->reason,
			$this->entryId,
			true,
			$this->failedEndedAttempts,
			$this->endedAttempts,
		);
	}
}
