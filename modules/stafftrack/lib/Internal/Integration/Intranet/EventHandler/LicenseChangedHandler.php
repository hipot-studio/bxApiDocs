<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Intranet\EventHandler;

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\StaffTrack\Internal\Integration\Rest\RestSchemaCache;

final class LicenseChangedHandler
{
	public static function onLicenseHasChanged(Event $event): void
	{
		try
		{
			RestSchemaCache::clean();
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
		}
	}
}
