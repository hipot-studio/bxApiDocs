<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Dictionary;

enum DeliveriesOnboardingMark: string
{
	case INTRO = 'intro';
	case DISTRIBUTE_AHA = 'distributeAha';
	case ISSUE_AHA = 'issueAha';
	case PRINT_AHA = 'printAha';
	case MARKS_AHA = 'marksAha';
	case BASES_AHA = 'basesAha';

	public function toOption(): Option
	{
		return match ($this)
		{
			self::INTRO => Option::DELIVERIES_ONBOARDING_INTRO_SHOWN,
			self::DISTRIBUTE_AHA => Option::DELIVERIES_ONBOARDING_DISTRIBUTE_AHA_SHOWN,
			self::ISSUE_AHA => Option::DELIVERIES_ONBOARDING_ISSUE_AHA_SHOWN,
			self::PRINT_AHA => Option::DELIVERIES_ONBOARDING_PRINT_AHA_SHOWN,
			self::MARKS_AHA => Option::DELIVERIES_ONBOARDING_MARKS_AHA_SHOWN,
			self::BASES_AHA => Option::DELIVERIES_ONBOARDING_BASES_AHA_SHOWN,
		};
	}
}
