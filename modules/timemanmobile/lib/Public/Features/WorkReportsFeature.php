<?php

namespace Bitrix\TimemanMobile\Public\Features;

use Bitrix\Main\Config\Option;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\Mobile\Config\Feature;
use Bitrix\Mobile\Config\FeatureFlag;
use Bitrix\StaffTrack\Public\Provider\CheckInTargetPortalProvider;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;

final class WorkReportsFeature extends FeatureFlag
{
	private const OPTION_NAME = 'work_reports_enabled';

	public function isEnabled(): bool
	{
		return Loader::includeModule('stafftrack')
			&& Loader::includeModule('stafftrackmobile')
			&& Feature::isEnabled(CheckInFeature::class)
			&& $this->isOptionEnabled();
	}

	public function enable(): void
	{
		Option::set('timemanmobile', self::OPTION_NAME, 'Y');
	}

	public function disable(): void
	{
		Option::set('timemanmobile', self::OPTION_NAME, 'N');
	}

	/**
	 * Returns whether the option of the work reports is on, whatever the check-in they are shown in says.
	 * The option nobody has set is on on a target portal of the check-in.
	 *
	 * @return bool
	 */
	public function isOptionEnabled(): bool
	{
		$option = Option::get('timemanmobile', self::OPTION_NAME, 'default');

		if ($option === 'default')
		{
			return $this->isTargetPortal();
		}

		return $option === 'Y';
	}

	private function isTargetPortal(): bool
	{
		return Loader::includeModule('stafftrack')
			&& class_exists(CheckInTargetPortalProvider::class)
			&& ServiceLocator::getInstance()->get(CheckInTargetPortalProvider::class)->isTargetPortal();
	}
}
