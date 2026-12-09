<?php

namespace Bitrix\StaffTrack\Access\Rule;

use Bitrix\Main\Access\AccessibleItem;

/**
 * The creation of an office is the circle's alone: an office manager manages the office he was given.
 */
class OfficeAddRule extends AbstractOfficeRule
{
	public function execute(?AccessibleItem $item = null, mixed $params = null): bool
	{
		return $this->getOfficeCustody()->isMember($this->user->getUserId());
	}
}
