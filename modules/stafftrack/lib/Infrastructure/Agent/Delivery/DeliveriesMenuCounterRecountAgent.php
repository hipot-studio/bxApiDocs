<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Agent\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveriesMenuCounterRecount;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;
use Bitrix\StaffTrack\Public\Services\Delivery\DeliveriesMenuCounter;

/**
 * The one-shot pass of the number «Without a driver» of the left menu requested by the changes of the deliveries
 * ({@see DeliveriesMenuCounterRecount}). While the lock is held the agent comes back after its interval; otherwise,
 * on a failure and while the deliveries are off it ends, and the agent of the days catches the number up. It is not
 * registered by the installer: the request adds it, and the removal of the module removes it.
 */
class DeliveriesMenuCounterRecountAgent
{
	private const MODULE_ID = 'stafftrack';

	public static function run(): string
	{
		try
		{
			if (static::isFlagEnabled() && !static::menuCounter()->refreshActive())
			{
				return DeliveriesMenuCounterRecount::AGENT_NAME;
			}
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'DeliveriesMenuCounterRecountAgent: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}

		return '';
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
