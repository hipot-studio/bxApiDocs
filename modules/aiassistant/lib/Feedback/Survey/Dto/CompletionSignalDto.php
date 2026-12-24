<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

/**
 * The verdict on one agent run: did the scenario finish the way the user asked.
 *
 * Only `completed_successfully` earns a run in the counter, so everything the portal cannot read
 * with confidence - an absent field, a status outside the contract, a verdict about another run -
 * arrives here as `uncertain` and keeps the form away.
 */
final class CompletionSignalDto
{
	public const STATUS_COMPLETED_SUCCESSFULLY = 'completed_successfully';
	public const STATUS_NOT_COMPLETED = 'not_completed';
	public const STATUS_UNCERTAIN = 'uncertain';

	public const REASON_INSUFFICIENT_CONTEXT = 'insufficient_context';

	private const KNOWN_STATUSES = [
		self::STATUS_COMPLETED_SUCCESSFULLY,
		self::STATUS_NOT_COMPLETED,
		self::STATUS_UNCERTAIN,
	];

	private const KNOWN_REASONS = [
		'requested_result_delivered',
		'requested_state_confirmed',
		'needs_clarification',
		'in_progress',
		'partial_result',
		'failed',
		'cancelled',
		self::REASON_INSUFFICIENT_CONTEXT,
		'confirmation_only',
	];

	public function __construct(
		public readonly string $status,
		public readonly string $reason = self::REASON_INSUFFICIENT_CONTEXT,
		public readonly ?string $runId = null,
		public readonly ?string $promptVersion = null,
	)
	{
	}

	public static function uncertain(?string $runId = null, ?string $promptVersion = null): self
	{
		return new self(self::STATUS_UNCERTAIN, self::REASON_INSUFFICIENT_CONTEXT, $runId, $promptVersion);
	}

	/**
	 * @param array<string, mixed> $signal the `feedback_signal` object of the callback
	 */
	public static function fromSignal(array $signal, string $runId): self
	{
		$status = is_string($signal['status'] ?? null) ? trim($signal['status']) : '';
		$promptVersion = is_string($signal['prompt_version'] ?? null) ? trim($signal['prompt_version']) : '';
		$promptVersion = $promptVersion === '' ? null : $promptVersion;

		if (!in_array($status, self::KNOWN_STATUSES, true))
		{
			return self::uncertain($runId, $promptVersion);
		}

		$reason = is_string($signal['reason'] ?? null) ? trim($signal['reason']) : '';

		return new self(
			$status,
			in_array($reason, self::KNOWN_REASONS, true) ? $reason : self::REASON_INSUFFICIENT_CONTEXT,
			$runId,
			$promptVersion,
		);
	}

	public function isCompletedSuccessfully(): bool
	{
		return $this->status === self::STATUS_COMPLETED_SUCCESSFULLY;
	}
}
