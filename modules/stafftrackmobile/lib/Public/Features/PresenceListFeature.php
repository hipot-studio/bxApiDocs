<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the presence list. The client reads it from `isPresenceListEnabled` of the map answer;
 * while it is off the list action answers `PRESENCE_UNAVAILABLE` and reads nothing.
 */
final class PresenceListFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
