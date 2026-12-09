<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

class OnboardingAgentScheduler
{
	public const TRANSITION_CHECK_AGENT_NAME =
		'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Office\\OfficesOnboardingAgent::checkTransition();'
	;
	public const RETRY_INTERVAL = 3600;
	public const TRANSITION_DELAY = 1800;

	private const MODULE_ID = 'stafftrack';

	public function scheduleTransitionCheck(int $at): void
	{
		$this->addAgent(self::TRANSITION_CHECK_AGENT_NAME, $at + $this->getTimeZoneOffset());
	}

	protected function addAgent(string $name, int $nextExecAt): void
	{
		\CAgent::AddAgent(
			$name,
			self::MODULE_ID,
			'N',
			self::RETRY_INTERVAL,
			'',
			'Y',
			ConvertTimeStamp($nextExecAt, 'FULL'),
			existError: false,
		);
	}

	protected function getTimeZoneOffset(): int
	{
		return (int)\CTimeZone::GetOffset();
	}
}
