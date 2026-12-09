<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Internal\Integration\StaffTrack;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Public\Provider\CheckInTargetPortalProvider;

/**
 * Whether stafftrack counts the portal a target of the defaults of the check-in. Without stafftrack, or with a
 * version that does not tell it, the portal is no target, and the options nobody has set read as off, as before.
 */
final class TargetPortal
{
	/**
	 * Returns true when stafftrack tells the portal is a target of the defaults of the check-in.
	 *
	 * @return bool
	 */
	public static function isTarget(): bool
	{
		return
			Loader::includeModule('stafftrack')
			&& class_exists(CheckInTargetPortalProvider::class)
			&& ServiceLocator::getInstance()->get(CheckInTargetPortalProvider::class)->isTargetPortal()
		;
	}
}
