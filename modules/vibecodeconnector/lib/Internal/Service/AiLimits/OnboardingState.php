<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\AiLimits;

class OnboardingState
{
	private const CATEGORY = 'vibecodeconnector';
	private const NAME = 'ai_limits_company_onboarding_seen_v1';

	public function read(int $actorId): ?bool
	{
		if ($actorId <= 0)
		{
			return null;
		}
		try
		{
			$value = \CUserOptions::GetOption(self::CATEGORY, self::NAME, false, $actorId);

			return is_bool($value) ? $value : null;
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	public function markSeen(int $actorId): bool
	{
		if ($actorId <= 0)
		{
			return false;
		}
		try
		{
			return \CUserOptions::SetOption(self::CATEGORY, self::NAME, true, false, $actorId) === true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}
}
