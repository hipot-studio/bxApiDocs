<?php

namespace Bitrix\StaffTrackMobile\Public\Features;

use Bitrix\Mobile\Config\FeatureFlag;
use Bitrix\Main\Config\Option;
use Bitrix\StaffTrackMobile\Internal\Integration\StaffTrack\TargetPortal;

final class CheckInFeature extends FeatureFlag
{
	private const OPTION_NAME = 'new_check_in_enabled';

	public function isEnabled(): bool
	{
		return $this->isOptionEnabled();
	}

	public function enable(): void
	{
		Option::set('stafftrackmobile', self::OPTION_NAME, 'Y');
	}

	public function disable(): void
	{
		Option::set('stafftrackmobile', self::OPTION_NAME, 'N');
	}

	private function isOptionEnabled(): bool
	{
		$option = Option::get('stafftrackmobile', self::OPTION_NAME, 'default');

		if ($option === 'default')
		{
			return TargetPortal::isTarget();
		}

		return $option === 'Y';
	}
}
