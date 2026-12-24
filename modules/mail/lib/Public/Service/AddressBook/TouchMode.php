<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Service\AddressBook;

/**
 * The way a contact of the personal address book is touched. Every mode makes the contact visible;
 * only the manual one also writes the data the user typed over the stored record.
 */
enum TouchMode: string
{
	/** A letter to the address was actually sent. */
	case Send = 'send';
	/** The contact is copied from the book of the owner of a shared mailbox. */
	case Copy = 'copy';
	/** The user added or edited the contact by hand. */
	case Manual = 'manual';

	public function overwritesData(): bool
	{
		return $this === self::Manual;
	}

	/**
	 * Whether the contact is out of reach of the mark of the history recalculation anyway: the mark skips the
	 * contacts added by hand, and the copy runs only once the recalculation is finished.
	 */
	public function isSafeFromRecount(): bool
	{
		return $this !== self::Send;
	}
}
