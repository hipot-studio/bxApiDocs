<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service;

use Bitrix\Disk\User;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;

/**
 * Template of the address of a user profile, as the portal is set up to keep it: the path the
 * intranet settings give for the site the viewer works on, with #user_id# in place of the user.
 *
 * An extranet viewer works on the extranet site, so the path is taken for that site and falls back
 * to the extranet directory of contacts; anybody else falls back to the employee directory of the
 * current site.
 */
final class UserProfilePathTemplate
{
	public const USER_ID_PLACEHOLDER = '#user_id#';

	private const INTRANET_PATH = 'company/personal/user/' . self::USER_ID_PLACEHOLDER . '/';
	private const EXTRANET_PATH = '/extranet/contacts/personal/user/' . self::USER_ID_PLACEHOLDER . '/';

	/**
	 * @param int $viewerId User the address is built for.
	 * @return string Template of the profile address with the placeholder of the user identifier.
	 */
	public function resolve(int $viewerId): string
	{
		$siteId = defined('SITE_ID') ? (string)SITE_ID : null;
		$default = (defined('SITE_DIR') ? (string)SITE_DIR : '/') . self::INTRANET_PATH;

		if ($this->isExtranetViewer($viewerId))
		{
			$siteId = (string)\CExtranet::getExtranetSiteID();
			$default = self::EXTRANET_PATH;
		}

		$path = trim((string)Option::get('intranet', 'path_user', $default, $siteId ?: false));

		return $path === '' ? $default : $path;
	}

	private function isExtranetViewer(int $viewerId): bool
	{
		if ($viewerId <= 0 || !Loader::includeModule('extranet'))
		{
			return false;
		}

		$viewer = User::loadById($viewerId);

		return $viewer instanceof User && $viewer->isExtranetUser();
	}
}
