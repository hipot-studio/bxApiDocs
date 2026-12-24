<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Type\Callback;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RoutingCleanup;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;

/**
 * The daily cleanup of the routing of the deliveries: the travel matrices of the past dates, the legs of the routes and
 * the calculations of the order, see {@see RoutingCleanup}. Runs once a day when the section is enabled.
 */
class RoutingCleanupAgent
{
	public const INTERVAL = 86400;

	private const MODULE_ID = 'stafftrack';

	public static function run(): Callback
	{
		try
		{
			if (static::isEnabled())
			{
				(new RoutingCleanup())->run(static::today());
			}
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'RoutingCleanupAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return new Callback([self::class, 'run']);
	}

	protected static function isEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesFlag::class);
	}

	/**
	 * The day of the server.
	 */
	protected static function today(): Date
	{
		return new Date();
	}
}
