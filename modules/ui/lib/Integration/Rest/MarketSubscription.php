<?php

namespace Bitrix\UI\Integration\Rest;

use Bitrix\Main\Loader;
use Bitrix\Rest\Marketplace\Client;

final class MarketSubscription
{
	public static function getEndDateTimestamp(): ?int
	{
		if (!Loader::includeModule('rest'))
		{
			return null;
		}

		return Client::getSubscriptionFinalDate()?->getTimestamp();
	}
}
