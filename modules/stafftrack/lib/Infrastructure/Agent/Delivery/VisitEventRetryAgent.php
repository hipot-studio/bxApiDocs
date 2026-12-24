<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitEventSender;

/**
 * Sends again the events of the visits the background job of the request did not get applied in CRM: CRM failed,
 * was not there or the job never ran. Runs every minute.
 */
class VisitEventRetryAgent
{
	public const INTERVAL = 60;

	private const AGENT_NAME = 'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\VisitEventRetryAgent::run();';
	private const MODULE_ID = 'stafftrack';

	public static function run(): string
	{
		try
		{
			static::sender()->send();
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'VisitEventRetryAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return self::AGENT_NAME;
	}

	protected static function sender(): VisitEventSender
	{
		return new VisitEventSender();
	}
}
