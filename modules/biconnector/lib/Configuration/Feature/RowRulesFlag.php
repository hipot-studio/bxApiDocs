<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Configuration\Feature;

use Bitrix\BIConnector\Access\Table\PermissionCacheResetNotifier;
use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The rollout switch of the rules on rows. Off by default.
 *
 * Asked through Configuration\Feature::isRowRulesEnabled() only: the rules ride on the table permission
 * axis, and that conjunction lives there.
 */
final class RowRulesFlag extends AbstractFlag
{
	/**
	 * Switching the rules on has to reach the consumers: the set they keep was computed without the rules
	 * and goes on opening every row.
	 */
	protected function onEnable(): void
	{
		$this->forceCacheReset();
	}

	/**
	 * And switching them off as well: a long cache would go on restricting rows after the rules are gone.
	 */
	protected function onDisable(): void
	{
		$this->forceCacheReset();
	}

	/**
	 * Forced, as for the switch of the axis: neither the per-hit memo of an earlier write nor a reading of
	 * the axis may swallow a switch of the rules.
	 */
	private function forceCacheReset(): void
	{
		PermissionCacheResetNotifier::notifyChanged(true);
	}
}
