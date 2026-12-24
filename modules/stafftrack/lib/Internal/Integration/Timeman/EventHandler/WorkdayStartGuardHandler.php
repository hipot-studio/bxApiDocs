<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Timeman\EventHandler;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeOnlyStartGuard;

/**
 * Handles timeman:OnBeforeWorkdayStart, sent before a new work day or shift is written: the ban of the start outside
 * the offices of the portal answers it. A cancel goes back as an error with the text for the employee, a status of
 * the place as a success; work time tracking sums the answers up and lets the start go on when a subscriber fails.
 */
class WorkdayStartGuardHandler
{
	private const MODULE_ID = 'stafftrack';

	public static function onBeforeWorkdayStart(Event $event): EventResult
	{
		$location = $event->getParameter('location');

		$decision = static::createGuard()->evaluate(
			(int)$event->getParameter('userId'),
			$event->getParameter('isAutoStart') === true,
			is_array($location) ? $location : null,
			supportsStartLocationRetry: $event->getParameter('supportsStartLocationRetry') === true,
		);

		if ($decision['blocked'])
		{
			$parameters = ['message' => $decision['message']];
			if (isset($decision['errorId']))
			{
				$parameters['errorId'] = $decision['errorId'];
			}

			return new EventResult(EventResult::ERROR, $parameters, self::MODULE_ID);
		}

		return new EventResult(
			EventResult::SUCCESS,
			['locationStatus' => $decision['locationStatus']],
			self::MODULE_ID,
		);
	}

	protected static function createGuard(): OfficeOnlyStartGuard
	{
		return new OfficeOnlyStartGuard();
	}
}
