<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Integration\Intranet\EventHandler;

use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Vibecodeconnector\Public\Command\Portal\PublishTariffEventCommand;

class PortalTariffEventHandler
{
	public static function onLicenseHasChanged(Event $event): void
	{
		try
		{
			$current = $event->getParameter('licenseType');
			if (!is_string($current) || $current === '')
			{
				return;
			}
			if (!static::isBitrix24Available())
			{
				return;
			}

			static::getCommand($current)->run();
		}
		catch (\Throwable)
		{
		}
	}

	protected static function isBitrix24Available(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected static function getCommand(string $current): PublishTariffEventCommand
	{
		return new PublishTariffEventCommand($current);
	}
}
