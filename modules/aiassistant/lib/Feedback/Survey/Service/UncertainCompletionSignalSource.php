<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Dto\CompletionSignalDto;

/**
 * The source used while the callback carries no verdict at all.
 *
 * An absent `feedback_signal` is an ordinary answer and not a failure: the run simply stays
 * unjudged, the counter of successful scenarios does not grow and the form is never shown.
 */
final class UncertainCompletionSignalSource implements CompletionSignalSource
{
	private ?string $runId;

	public function __construct(?string $runId = null)
	{
		$this->runId = $runId;
	}

	public function resolve(array $responseBody): CompletionSignalDto
	{
		return CompletionSignalDto::uncertain($this->runId);
	}
}
