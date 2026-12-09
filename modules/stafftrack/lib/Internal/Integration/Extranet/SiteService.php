<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Extranet;

use Bitrix\Main\Config\Option;

class SiteService
{
	public static function isExtranetSite(): bool
	{
		$extranetSiteId = Option::get('extranet', 'extranet_site');

		return $extranetSiteId !== '' && defined('SITE_ID') && SITE_ID === $extranetSiteId;
	}
}
