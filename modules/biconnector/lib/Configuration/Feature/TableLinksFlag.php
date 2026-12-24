<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Configuration\Feature;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the links between table rows. Off by default.
 *
 * Asked through Configuration\Feature::isTableLinksEnabled() only: the links ride on the rules on rows, and that
 * conjunction lives there. Turned on after the rules on rows are released and never turned off.
 */
final class TableLinksFlag extends AbstractFlag
{
	/**
	 * The links narrow the rows of the child tables as soon as they are on: a long cache would go on opening them.
	 */
	protected function onEnable(): void
	{
		PermissionCacheResetNotifier::notifyChanged(true);
	}

	/**
	 * And widen them when off: a long cache would go on hiding the rows the links hid.
	 */
	protected function onDisable(): void
	{
		PermissionCacheResetNotifier::notifyChanged(true);
	}
}
