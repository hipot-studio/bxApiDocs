<?php

declare(strict_types=1);

namespace Bitrix\Timeman\V2\Public\Event;

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Timeman\V2\Public\Dto\Record\StartContext;

/**
 * Asks the subscribers whether a work day or a shift may start, before the record of the start is written.
 * Only a new start is asked about: a pause, a continue and a relaunch of the day are not.
 *
 * Parameters: `userId`, `device` (null when the client does not tell it), `isAutoStart`, `location` —
 * null or `{status, latitude, longitude, accuracy}` of the place the client sent. An optional true value for
 * `supportsStartLocationRetry` indicates a manual start the client can retry with a location.
 *
 * A subscriber cancels the start with `EventResult::ERROR` carrying the text for the employee in `message`.
 * A subscriber may also return `errorId: START_LOCATION_REQUIRED` for a client that supports retry.
 * A subscriber that lets the start go on may mark it with the status of its place: `EventResult::SUCCESS` with
 * `locationStatus` of `unknown` or `denied`. A subscriber that fails never stops the start.
 */
final class OnBeforeWorkdayStartEvent extends Event
{
	public const TYPE = 'OnBeforeWorkdayStart';
	public const START_LOCATION_REQUIRED = 'START_LOCATION_REQUIRED';

	public const LOCATION_STATUS_UNKNOWN = 'unknown';
	public const LOCATION_STATUS_DENIED = 'denied';

	private const LOCATION_STATUSES = [
		self::LOCATION_STATUS_UNKNOWN,
		self::LOCATION_STATUS_DENIED,
	];

	public function __construct(int $userId, ?string $device, ?StartContext $context, bool $isAutoStart = false)
	{
		$parameters = [
			'userId' => $userId,
			'device' => $device,
			'isAutoStart' => $isAutoStart,
			'location' => $context?->location?->toArray(),
		];

		if (!$isAutoStart && $context?->supportsStartLocationRetry === true)
		{
			$parameters['supportsStartLocationRetry'] = true;
		}

		parent::__construct('timeman', self::TYPE, $parameters);
	}

	/**
	 * Sends the event and sums up the answers: the first cancel wins, otherwise the first known status of the
	 * place is taken.
	 *
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string, errorId?: string}
	 */
	public static function dispatch(
		int $userId,
		?string $device,
		?StartContext $context,
		bool $isAutoStart = false,
	): array
	{
		$event = new self($userId, $device, $context, $isAutoStart);
		// In debug mode the event manager keeps the exception of a subscriber and goes on to the next one
		// instead of throwing it out of the start.
		$event->turnDebugOn();

		try
		{
			$event->send();
		}
		catch (\Throwable $exception)
		{
			self::log($exception);
		}

		foreach ($event->getExceptions() as $exception)
		{
			self::log($exception);
		}

		return self::summarize(
			$event->getResults(),
			$event->getParameter('supportsStartLocationRetry') === true,
		);
	}

	/**
	 * @param EventResult[] $results
	 * @return array{blocked: bool, message: ?string, locationStatus: ?string, errorId?: string}
	 */
	private static function summarize(array $results, bool $supportsStartLocationRetry): array
	{
		$locationStatus = null;

		foreach ($results as $result)
		{
			$parameters = $result->getParameters();
			$parameters = is_array($parameters) ? $parameters : [];

			if ($result->getType() === EventResult::ERROR)
			{
				$message = $parameters['message'] ?? null;
				if (is_string($message) && trim($message) !== '')
				{
					$blocked = [
						'blocked' => true,
						'message' => $message,
						'locationStatus' => null,
					];
					if (
						$supportsStartLocationRetry
						&& ($parameters['errorId'] ?? null) === self::START_LOCATION_REQUIRED
					)
					{
						$blocked['errorId'] = self::START_LOCATION_REQUIRED;
					}

					return $blocked;
				}

				continue;
			}

			$status = $parameters['locationStatus'] ?? null;
			if (
				$locationStatus === null
				&& $result->getType() === EventResult::SUCCESS
				&& in_array($status, self::LOCATION_STATUSES, true)
			)
			{
				$locationStatus = $status;
			}
		}

		return [
			'blocked' => false,
			'message' => null,
			'locationStatus' => $locationStatus,
		];
	}

	private static function log(\Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}
}
