<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Analytics\AnalyticsEvent;

/**
 * Events of the deliveries section for the analytics of the portal. A parameter of an event is `name_value` with one
 * underscore, so a value made of words joined by underscores goes in camel case.
 */
class DeliveryAnalytics
{
	/** The driver is chosen in the menu of the driver of a stop. */
	public const HOW_PICKER = 'picker';
	/** The stop is moved to another group. */
	public const HOW_MOVE = 'move';

	private const TOOL = 'stafftrack';
	private const CATEGORY = 'deliveries';
	private const EVENT_DISTRIBUTE = 'distribute';
	private const EVENT_DRIVER_CHANGE = 'driver_change';

	/**
	 * Notes a written distribution: its goal and scope, the stops of the scope and those of them given a driver.
	 */
	public function distributed(int $userId, string $goal, string $scope, int $total, int $assigned): void
	{
		try
		{
			$event = new AnalyticsEvent(self::EVENT_DISTRIBUTE, self::TOOL, self::CATEGORY);
			$event
				->setUserId($userId)
				->setP1($this->parameter('goal', $goal))
				->setP2($this->parameter('scope', $scope))
				->setP3($this->parameter('total', (string)$total))
				->setP4($this->parameter('assigned', (string)$assigned))
			;

			$this->send($event);
		}
		catch (\Throwable)
		{
			// The distribution is written already: a lost event must not turn it into a failure.
		}
	}

	/**
	 * Notes that the user changed by hand the driver a distribution gave a stop.
	 *
	 * @param string $how {@see self::HOW_PICKER} or {@see self::HOW_MOVE}
	 */
	public function driverChanged(int $userId, string $how): void
	{
		try
		{
			$event = new AnalyticsEvent(self::EVENT_DRIVER_CHANGE, self::TOOL, self::CATEGORY);
			$event
				->setUserId($userId)
				->setElement($how)
			;

			$this->send($event);
		}
		catch (\Throwable)
		{
			// The driver is changed already: a lost event must not turn the change into a failure.
		}
	}

	protected function send(AnalyticsEvent $event): void
	{
		$event->send();
	}

	private function parameter(string $name, string $value): string
	{
		return $name . '_' . lcfirst(str_replace('_', '', ucwords($value, '_')));
	}
}
