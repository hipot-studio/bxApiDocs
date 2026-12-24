<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;
use Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter;

/**
 * Recounts the number «Without a driver» of the left menu for the day of every recipient: the steps look back a week
 * from today, so the number changes at midnight with no change of the deliveries to recount it. The totals of a day
 * come from the cache and only a changed number is written. Runs every 15 minutes, and does nothing while the
 * deliveries are off.
 */
class DeliveriesMenuCounterAgent
{
	public const INTERVAL = 900;

	private const AGENT_NAME = 'Bitrix\\StaffTrack\\Infrastructure\\Agent\\Delivery\\DeliveriesMenuCounterAgent::run();';
	private const MODULE_ID = 'stafftrack';

	public static function run(): string
	{
		try
		{
			if (static::isFlagEnabled())
			{
				static::menuCounter()->refreshDays();
			}
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'DeliveriesMenuCounterAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return self::AGENT_NAME;
	}

	protected static function menuCounter(): DeliveriesMenuCounter
	{
		return new DeliveriesMenuCounter();
	}

	protected static function isFlagEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesFlag::class);
	}
}
