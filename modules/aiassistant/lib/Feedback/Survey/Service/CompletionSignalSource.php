<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Service;

use Bitrix\AiAssistant\Feedback\Survey\Dto\CompletionSignalDto;

/**
 * Where the verdict on a finished agent run comes from.
 *
 * The portal never decides on its own whether a scenario succeeded, so an implementation that has
 * nothing to read answers `uncertain` instead of guessing.
 */
interface CompletionSignalSource
{
	/**
	 * @param array<string, mixed> $responseBody the body of the callback of the agent
	 */
	public function resolve(array $responseBody): CompletionSignalDto;
}
