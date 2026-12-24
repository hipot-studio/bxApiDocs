<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The switch of the one-time recalculation of the address book, off until the portal turns it on. The update binds
 * the recalculation regardless of the flag of the address book interface, so the hidden marks are ready by the time
 * that flag is on; while this flag is off the recalculation writes nothing, and turning it off stops the writing at
 * the next step and keeps the cursors.
 */
final class AddressBookRecountFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	/**
	 * Binds the recalculation again in case its agent is gone; a bound one keeps its state.
	 */
	protected function onEnable(): void
	{
		AddressBookTouchesFeature::bindRecount();
	}

	protected function onDisable(): void
	{
	}
}
