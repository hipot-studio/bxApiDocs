<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Bitrix24;

use Bitrix\Crm\Integration\Bitrix24Manager;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Whether the tariff of the portal lets an activity carry its location into the calendar event. Switched off, legacy
 * drops the location of an added activity and keeps the stored one on an update
 * ({@see \CCrmActivity::isLocationFeatureEnabled()}).
 *
 * @internal
 */
class CalendarLocationFeature
{
	private const FEATURE_ID = 'calendar_location';

	/**
	 * The instance the service locator holds under the name of the class, a new one otherwise.
	 */
	public static function getInstance(): self
	{
		$locator = ServiceLocator::getInstance();

		return $locator->has(self::class) ? $locator->get(self::class) : new self();
	}

	public function isEnabled(): bool
	{
		return Bitrix24Manager::isFeatureEnabled(self::FEATURE_ID);
	}
}
