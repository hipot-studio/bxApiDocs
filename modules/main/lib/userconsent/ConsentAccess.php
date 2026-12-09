<?php

/**
 * Bitrix Framework
 * @package bitrix
 * @subpackage main
 * @copyright 2001-2026 Bitrix
 */
namespace Bitrix\Main\UserConsent;

use Bitrix\Main\Engine\CurrentUser;

/**
 * Class ConsentAccess
 * @package Bitrix\Main\UserConsent
 */
final class ConsentAccess
{
	/**
	 * Returns true when the current user may record a consent on behalf of the given user. A consent without
	 * a user and a consent of the current user are always allowed, a consent of another user requires
	 * the `edit_all_users` operation.
	 *
	 * @param int $userId Id of the user the consent is recorded for; zero or less means no user.
	 * @param CurrentUser $currentUser User the request is executed on behalf of.
	 * @return bool
	 */
	public static function canAddForUser(int $userId, CurrentUser $currentUser): bool
	{
		if ($userId <= 0)
		{
			return true;
		}

		if ($userId === (int)$currentUser->getId())
		{
			return true;
		}

		return $currentUser->canDoOperation('edit_all_users');
	}
}
