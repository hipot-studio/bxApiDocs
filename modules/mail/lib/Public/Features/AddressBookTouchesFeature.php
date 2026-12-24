<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Mail\Internal\Agent\AddressBook\ContactStatusRecountStepper;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Option;

/**
 * Hides contacts the user never touched from the address book readers and copies contacts on mailbox sharing.
 * The STATUS marker is written regardless of the flag, and the recalculation of the history runs without it:
 * the update binds it, and {@see AddressBookRecountFeature} is its own switch. The flag is portal-wide, as the
 * readers switch to the ACTIVE status alone once the recalculation of the portal is settled.
 */
final class AddressBookTouchesFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	protected function onEnable(): void
	{
	}

	/**
	 * Statuses stay as they are: the readers simply stop filtering. The recalculation goes on.
	 */
	protected function onDisable(): void
	{
	}

	/**
	 * Binds the one-time recalculation of the history unless it is settled: a done one still owes the pass over
	 * the touched contacts if the flag was turned off during it. Safe to call repeatedly: the agent is added once and
	 * keeps its state. The update and the enabling of {@see AddressBookRecountFeature} call it.
	 */
	public static function bindRecount(): void
	{
		if (!self::isRecountSettled())
		{
			ContactStatusRecountStepper::storeDoneMarkRow();
			ContactStatusRecountStepper::bind();
		}
	}

	/**
	 * A fallback for a portal the update did not bind the recalculation on: binds it while its flag is on and it is
	 * neither settled nor bound. Reads only the cached flag and options, so it fits a page hit.
	 */
	public static function bindRecountIfMissing(): void
	{
		if (
			!Feature::isEnabled(AddressBookRecountFeature::class)
			|| self::isRecountSettled()
			|| self::isRecountBound()
		)
		{
			return;
		}

		self::bindRecount();
	}

	/**
	 * The state option of a bound stepper lives until the stepper finishes.
	 */
	public static function isRecountBound(): bool
	{
		return Option::get('main.stepper.mail', ContactStatusRecountStepper::class, '') !== '';
	}

	public static function isRecountDone(): bool
	{
		return Option::get('mail', ContactStatusRecountStepper::DONE_OPTION, 'N') === 'Y';
	}

	/**
	 * The done mark is set before the last pass of the recalculation, which makes the touched contacts ACTIVE;
	 * the settled mark is set at the end of that pass, and no TOUCHED contact is left by then.
	 */
	public static function isRecountSettled(): bool
	{
		return Option::get('mail', ContactStatusRecountStepper::SETTLED_OPTION, 'N') === 'Y';
	}
}
