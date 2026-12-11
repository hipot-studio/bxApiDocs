<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Intranet;

use Bitrix\Main\Loader;

final class IntranetUser
{
	public static function isFromIntranet(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return !Loader::includeModule('intranet') || \Bitrix\Intranet\Util::isIntranetUser($userId);
	}
}
