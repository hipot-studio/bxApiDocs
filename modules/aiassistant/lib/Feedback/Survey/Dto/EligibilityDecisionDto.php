<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Feedback\Survey\Dto;

use Bitrix\AiAssistant\Feedback\Survey\Config\SurveyVersion;

/**
 * The answer of the eligibility service: either the form is allowed in this answer of the agent,
 * or it is suppressed by exactly one rule.
 *
 * A suppressed decision is not an error: every reason is a normal outcome and goes to the product
 * analytics as it is, so the funnel of the survey stays readable.
 */
final class EligibilityDecisionDto
{
	public const REASON_SURVEY_INACTIVE = 'survey_inactive';
	public const REASON_REGION_EXCLUDED = 'region_excluded';
	public const REASON_USER_TYPE_EXCLUDED = 'user_type_excluded';
	public const REASON_NOT_IN_SAMPLE = 'not_in_sample';
	public const REASON_NOT_AGENT_MODE = 'not_agent_mode';
	public const REASON_MESSAGE_TYPE_EXCLUDED = 'message_type_excluded';
	public const REASON_SCENARIO_NOT_COMPLETED = 'scenario_not_completed';
	public const REASON_CLASSIFIER_UNCERTAIN = 'classifier_uncertain';
	public const REASON_BELOW_MIN_SCENARIOS = 'below_min_scenarios';
	public const REASON_ALREADY_ANSWERED = 'already_answered';
	public const REASON_COOLDOWN = 'cooldown';
	public const REASON_ACTIVE_FORM = 'active_form';
	public const REASON_POSTPONED = 'postponed';
	public const REASON_MAX_ATTEMPTS = 'max_attempts';
	public const REASON_USER_CONTINUED = 'user_continued';
	public const REASON_LOCALE_NOT_SUPPORTED = 'locale_not_supported';
	public const REASON_NOT_SUPPORTED = 'not_supported';

	private function __construct(
		public readonly bool $allowed,
		public readonly ?string $suppressReason = null,
		public readonly ?SurveyVersion $version = null,
		public readonly ?int $userId = null,
		public readonly ?string $runId = null,
	)
	{
	}

	public static function allow(SurveyVersion $version, int $userId, string $runId): self
	{
		return new self(true, null, $version, $userId, $runId);
	}

	public static function suppress(string $reason, ?SurveyVersion $version = null): self
	{
		return new self(false, $reason, $version);
	}

	public function isSuppressedBy(string $reason): bool
	{
		return !$this->allowed && $this->suppressReason === $reason;
	}
}
