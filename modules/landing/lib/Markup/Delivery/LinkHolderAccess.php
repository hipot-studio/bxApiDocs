<?php

namespace Bitrix\Landing\Markup\Delivery;

use Bitrix\Landing\Internals\LandingTable;
use Bitrix\Landing\Rights;
use Bitrix\Main\UserTable;

/**
 * Whether the holder of a link of the editor view may still get the files of the page (API-12).
 *
 * The links of the editor view live for years (FileLinkSigner::EDITOR_TERM), so their term is no term
 * of the access: the holder is checked on every request instead - the user exists, is active and not
 * blocked, and holds the edit right of the page now. The right is read for the given user, not for the
 * current one: the frame sends no cookies, and the global state of the rights is not touched. The
 * answers are kept for the hit only: a right taken away or a user blocked refuses the next request.
 */
class LinkHolderAccess
{
	/** @var array<string, bool> */
	private static array $answers = [];

	public function canEdit(int $userId, int $landingId): bool
	{
		if ($userId <= 0 || $landingId <= 0)
		{
			return false;
		}

		$key = $userId . ':' . $landingId;
		if (!isset(self::$answers[$key]))
		{
			self::$answers[$key] = $this->isActiveUser($userId) && $this->hasEditRight($userId, $landingId);
		}

		return self::$answers[$key];
	}

	/**
	 * Forgets the answers of the hit.
	 */
	public static function reset(): void
	{
		self::$answers = [];
	}

	private function isActiveUser(int $userId): bool
	{
		$user = UserTable::getList([
			'select' => ['ID', 'ACTIVE', 'BLOCKED'],
			'filter' => ['=ID' => $userId],
			'limit' => 1,
		])->fetch();

		return $user && $user['ACTIVE'] === 'Y' && $user['BLOCKED'] !== 'Y';
	}

	private function hasEditRight(int $userId, int $landingId): bool
	{
		// the query bypasses Landing::getList(): its access filter is the one of the current user
		$landing = LandingTable::query()
			->setSelect(['SITE_ID'])
			->where('ID', $landingId)
			->setLimit(1)
			->fetch()
		;
		if (!$landing)
		{
			return false;
		}

		return in_array(
			Rights::ACCESS_TYPES['edit'],
			Rights::getUserOperationsForSite($userId, (int)$landing['SITE_ID']),
			true,
		);
	}
}
