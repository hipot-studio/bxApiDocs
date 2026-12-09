<?php

namespace Bitrix\StaffTrack\Access\Rule;

use Bitrix\Main\Access\AccessibleItem;

/**
 * Who sees the staff of an office is the circle's alone to decide, for every office: the office manager edits
 * and deletes the office he was given, but does not manage the access to its staff.
 */
class OfficeManageAccessRule extends AbstractOfficeRule
{
	/**
	 * @param mixed $params the parameters of the check, not needed for the answer
	 */
	public function execute(?AccessibleItem $item = null, $params = null): bool
	{
		return $this->getOfficeCustody()->isMember($this->user->getUserId());
	}
}
