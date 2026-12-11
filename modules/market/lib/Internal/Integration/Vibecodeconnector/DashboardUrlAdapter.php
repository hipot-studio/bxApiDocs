<?php

declare(strict_types=1);

namespace Bitrix\Market\Internal\Integration\Vibecodeconnector;

use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Provider\VibecodeUrlProvider;
use Bitrix\Vibecodeconnector\Public\Service\AvailabilityService;
use Throwable;

final class DashboardUrlAdapter
{
	public function getUrlForUser(int $userId): ?string
	{
		if ($userId <= 0 || !Loader::includeModule('vibecodeconnector'))
		{
			return null;
		}

		try
		{
			if (!(new AvailabilityService())->isAvailableForUser($userId))
			{
				return null;
			}

			return (new VibecodeUrlProvider())->getDashboardUrl($userId);
		}
		catch (Throwable)
		{
			return null;
		}
	}
}
