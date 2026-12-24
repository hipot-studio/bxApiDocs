<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

/**
 * Everything the decision about the survey form needs from the finished run of the agent.
 *
 * The values are collected by the caller: the service itself reads only the survey configuration
 * and the stored state of the user, so the same context can be built in both publication paths.
 */
final class EligibilityContextDto
{
	public const USER_TYPE_EMPLOYEE = 'employee';
	public const USER_TYPE_EXTRANET = 'extranet';
	public const USER_TYPE_COLLABER = 'collaber';

	public function __construct(
		public readonly int $userId,
		public readonly string $runId,
		public readonly CompletionSignalDto $signal,
		public readonly string $region = '',
		public readonly string $languageCode = '',
		public readonly string $userType = self::USER_TYPE_EMPLOYEE,
		public readonly bool $isAgentMode = false,
		public readonly bool $isRegularUserMessage = false,
		public readonly bool $userContinued = false,
		public readonly bool $isFormBlockSupported = true,
	)
	{
	}
}
