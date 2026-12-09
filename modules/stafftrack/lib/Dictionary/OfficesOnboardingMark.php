<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Dictionary;

enum OfficesOnboardingMark: string
{
	case STAGE1_POPUP = 'stage1Popup';
	case GENERAL_AHA = 'generalAha';
	case MAP_HINT = 'mapHint';
	case TAB_AHA = 'tabAha';
	case PROFILE_POPUP = 'profilePopup';

	public function toOption(): Option
	{
		return match ($this)
		{
			self::STAGE1_POPUP => Option::OFFICES_ONBOARDING_STAGE1_POPUP_SHOWN,
			self::GENERAL_AHA => Option::OFFICES_ONBOARDING_GENERAL_AHA_SHOWN,
			self::MAP_HINT => Option::OFFICES_ONBOARDING_MAP_HINT_SHOWN,
			self::TAB_AHA => Option::OFFICES_ONBOARDING_TAB_AHA_SHOWN,
			self::PROFILE_POPUP => Option::OFFICES_ONBOARDING_PROFILE_POPUP_SHOWN,
		};
	}
}
