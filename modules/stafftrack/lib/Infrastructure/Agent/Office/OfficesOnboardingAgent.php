<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Office;

use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\OnboardingAgentScheduler;
use Bitrix\StaffTrack\Internal\Service\OfficesOnboarding\StageService;

class OfficesOnboardingAgent
{
	public static function checkTransition(): string
	{
		return static::createStageService()->checkTransition()
			? ''
			: OnboardingAgentScheduler::TRANSITION_CHECK_AGENT_NAME
		;
	}

	protected static function createStageService(): StageService
	{
		return new StageService();
	}
}
