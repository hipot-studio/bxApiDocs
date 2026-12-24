<?php

namespace Bitrix\StaffTrack\Dictionary;

/**
 * The wire codes of the office directory that more than one layer answers with: the commands of the
 * card and the service of the photos refuse for the same two reasons, and a client tells one refusal
 * from another by the value alone. Declared once so that renaming one renames it everywhere.
 */
final class OfficeErrorCode
{
	public const ACCESS_DENIED = 'STAFFTRACK_OFFICE_ACCESS_DENIED';
	public const NOT_FOUND = 'STAFFTRACK_OFFICE_NOT_FOUND';

	/**
	 * The office is held by another operation over the office itself, and the answer comes before any
	 * write: a client is told to come back rather than told that nothing was saved.
	 */
	public const BUSY = 'STAFFTRACK_OFFICE_BUSY';

	/**
	 * The geo zone of the office being saved overlaps the zone of one already in the directory. The
	 * nearest of the overlapped travels with the refusal, so a client names the office it clashes with
	 * rather than the rule alone.
	 */
	public const GEO_ZONE_OVERLAP = 'STAFFTRACK_OFFICE_GEO_ZONE_OVERLAP';

	/**
	 * The card was changed by someone else since the caller read it, and nothing was written: the caller
	 * reads the office again rather than overwrite the change it has not seen.
	 */
	public const VERSION_CONFLICT = 'STAFFTRACK_OFFICE_VERSION_CONFLICT';

	/**
	 * The key a caller names its attempt to save a card by is not of the expected form, and nothing was
	 * written: without a key a repeat of a lost answer cannot be told from an edit of someone else.
	 */
	public const INVALID_SAVE_ATTEMPT_KEY = 'STAFFTRACK_OFFICE_INVALID_SAVE_ATTEMPT_KEY';

	/**
	 * The office the staff of a removed one was to go to is not in the directory, and nothing was
	 * removed: a client drops the transfer rather than tells the person the office they remove is gone.
	 */
	public const TRANSFER_TARGET_NOT_FOUND = 'STAFFTRACK_OFFICE_TRANSFER_TARGET_NOT_FOUND';

	/**
	 * The office of transfer is the removed office itself or a negative identifier, and nothing was
	 * removed. Refused by the input before any office is looked at.
	 */
	public const INVALID_TRANSFER_TARGET = 'STAFFTRACK_OFFICE_INVALID_TRANSFER_TARGET';

	/**
	 * The person named the office manager is dismissed, deactivated or gone, and nothing was written: a
	 * client shows the refusal at the field and keeps the rest of the form.
	 */
	public const OFFICE_MANAGER_INACTIVE = 'STAFFTRACK_OFFICE_MANAGER_INACTIVE';

	/**
	 * The person named the office manager is an external user - of the extranet or a collaber - and nothing
	 * was written. Told apart from an inactive one, so a client names the reason at the field.
	 */
	public const OFFICE_MANAGER_EXTERNAL = 'STAFFTRACK_OFFICE_MANAGER_EXTERNAL';

	/** The caller already sees the staff of the office, so there is nothing to request. */
	public const ACCESS_ALREADY_AVAILABLE = 'STAFFTRACK_OFFICE_ACCESS_ALREADY_AVAILABLE';

	/** The request of the caller to the office is still waiting for a decision. */
	public const ACCESS_REQUEST_PENDING = 'STAFFTRACK_OFFICE_ACCESS_REQUEST_PENDING';

	/** Nobody could decide on a request of the caller: no head and no administrator. */
	public const ACCESS_REQUEST_NO_RECIPIENTS = 'STAFFTRACK_OFFICE_ACCESS_REQUEST_NO_RECIPIENTS';

	/** The request could not be delivered to anybody, and nothing of it was kept. */
	public const ACCESS_REQUEST_UNAVAILABLE = 'STAFFTRACK_OFFICE_ACCESS_REQUEST_UNAVAILABLE';

	/**
	 * A grant or a close of an access came to an office no longer shown on request alone, and nothing was written:
	 * the screen read anew, when it could be, travels with the refusal.
	 */
	public const STAFF_VISIBILITY_CHANGED = 'STAFFTRACK_OFFICE_STAFF_VISIBILITY_CHANGED';

	/**
	 * The request is not waiting in this office under the revision the caller saw - another member decided on it
	 * first, or it was closed - and nothing was decided: the screen read anew, when it could be, travels with the
	 * refusal.
	 */
	public const ACCESS_REQUEST_CLOSED = 'STAFFTRACK_OFFICE_ACCESS_REQUEST_CLOSED';

	/**
	 * The access the caller closes was closed by someone else first: the screen read anew, when it could be,
	 * travels with the refusal.
	 */
	public const ACCESS_ALREADY_REVOKED = 'STAFFTRACK_OFFICE_ACCESS_ALREADY_REVOKED';

	/** The caller decided on his own request, which nobody may, and nothing was decided. */
	public const ACCESS_REQUEST_OWN = 'STAFFTRACK_OFFICE_ACCESS_REQUEST_OWN';

	/** The mode of the office or the decision on a request is none the module knows, and nothing was written. */
	public const INVALID_ACCESS_VALUE = 'STAFFTRACK_OFFICE_INVALID_ACCESS_VALUE';

	public const INVALID_PHOTO_FILE = 'STAFFTRACK_OFFICE_INVALID_PHOTO_FILE';
	public const PHOTO_LIMIT_REACHED = 'STAFFTRACK_OFFICE_PHOTO_LIMIT_REACHED';
}
