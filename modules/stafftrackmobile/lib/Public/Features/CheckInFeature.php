<?php

namespace Bitrix\StaffTrackMobile\Public\Features;

use Bitrix\Mobile\Config\FeatureFlag;
use Bitrix\Main\Config\Option;
use Bitrix\StaffTrackMobile\Internal\Integration\StaffTrack\CheckInRestSchema;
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
		$this->store('Y');
	}

	public function disable(): void
	{
		$this->store('N');
	}

	private function store(string $value): void
	{
		$storedValue = Option::getRealValue('stafftrackmobile', self::OPTION_NAME, '');

		Option::set('stafftrackmobile', self::OPTION_NAME, $value);

		if ($storedValue !== $value)
		{
			CheckInRestSchema::refresh();
		}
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
