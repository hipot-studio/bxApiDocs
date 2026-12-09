<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Filter;

use Bitrix\Tasks\Helper\Filter;

/**
 * The role presets of a task list (doing, set by me, ...) are offered to mobile by a switch of
 * the tasks helper. The switch is asked for by name: an older `tasks` on the portal does not have it
 * yet, and mobile has to go on without the presets rather than fail the request.
 */
final class RolePresets
{
	private const MOBILE_SWITCH = 'setRolePresetsEnabledForMobile';

	/**
	 * Turns the presets on for the request being served. Called before the filter is read: it makes
	 * getDefaultRoleId() answer from the presets instead of reaching getOptions()->getFilter(), which
	 * can write to b_user_option on every list request.
	 */
	public static function enableForMobile(): void
	{
		if (method_exists(Filter::class, self::MOBILE_SWITCH))
		{
			Filter::setRolePresetsEnabledForMobile(true);
		}
	}
}
