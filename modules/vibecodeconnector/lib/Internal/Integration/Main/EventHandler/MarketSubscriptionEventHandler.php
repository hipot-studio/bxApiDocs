<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Main\EventHandler;

use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Command\Portal\PublishMarketSubscriptionEventCommand;

class MarketSubscriptionEventHandler
{
	public static function onAfterSetOption(Event $event): void
	{
		$value = $event->getParameter('value');
		if (
			$event->getParameter('moduleId') !== 'bitrix24'
			|| $event->getParameter('name') !== '~mp24_paid'
			|| $event->getParameter('siteId') !== ''
			|| !in_array($value, ['T', 'Y', 'N'], true)
		)
		{
			return;
		}

		try
		{
			if (static::isBitrix24Available())
			{
				static::getCommand($value)->run();
			}
		}
		catch (\Throwable)
		{
		}
	}

	protected static function isBitrix24Available(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected static function getCommand(string $value): PublishMarketSubscriptionEventCommand
	{
		return new PublishMarketSubscriptionEventCommand($value);
	}
}
