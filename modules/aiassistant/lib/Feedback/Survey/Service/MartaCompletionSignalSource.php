<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Dto\CompletionSignalDto;

/**
 * Reads the verdict Marta puts into the `feedback_signal` field of the final callback.
 *
 * The verdict is taken only when it names the very run the callback belongs to: `run_id` is the
 * `contextId` of the session, and a value that does not match it describes somebody else's run.
 */
final class MartaCompletionSignalSource implements CompletionSignalSource
{
	public const SIGNAL_FIELD = 'feedback_signal';

	private ?string $expectedRunId;

	public function __construct(?string $expectedRunId = null)
	{
		$this->expectedRunId = $expectedRunId;
	}

	/**
	 * The portal works with a Marta that does not send the field yet: without it there is nothing
	 * to read, and the stub keeps the survey silent.
	 *
	 * @param array<string, mixed> $responseBody
	 */
	public static function forResponse(array $responseBody, ?string $expectedRunId = null): CompletionSignalSource
	{
		return self::carriesSignal($responseBody)
			? new self($expectedRunId)
			: new UncertainCompletionSignalSource($expectedRunId);
	}

	/**
	 * @param array<string, mixed> $responseBody
	 */
	public static function carriesSignal(array $responseBody): bool
	{
		return is_array($responseBody[self::SIGNAL_FIELD] ?? null);
	}

	public function resolve(array $responseBody): CompletionSignalDto
	{
		if (!self::carriesSignal($responseBody))
		{
			return CompletionSignalDto::uncertain($this->expectedRunId);
		}

		$signal = $responseBody[self::SIGNAL_FIELD];
		$runId = is_string($signal['run_id'] ?? null) ? trim($signal['run_id']) : '';

		if ($runId === '' || $runId !== $this->expectedRunId)
		{
			return CompletionSignalDto::uncertain($this->expectedRunId);
		}

		return CompletionSignalDto::fromSignal($signal, $runId);
	}
}
