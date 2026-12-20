<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Access\UnifiedLink;

use Bitrix\Disk\User;

final class ExternalLinkPasswordRule
{
	/**
	 * Decided by who the user is, not by the module extranet: on a portal without it an external user
	 * (a guest of the document editor or of a call, an email user) is not an extranet user either.
	 */
	public static function isRequiredFor(User $user): bool
	{
		return !$user->isIntranetUser() && !$user->isCollaber();
	}
}
