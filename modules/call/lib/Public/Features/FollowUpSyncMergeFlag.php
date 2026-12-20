<?php

declare(strict_types=1);

namespace Bitrix\Call\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * call.followup.list and call.followup.get serve the follow-ups of Sync meetings next to the ones of calls.
 *
 * On by default: the flag is the switch that turns the merge off. It has no legacy option, so it is not listed in
 * {@see Registry}.
 */
final class FollowUpSyncMergeFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
