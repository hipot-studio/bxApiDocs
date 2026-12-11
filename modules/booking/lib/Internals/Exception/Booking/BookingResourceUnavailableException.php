<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\Booking;

use Bitrix\Booking\Internals\Exception\Exception;

/**
 * The message never reaches a person: the interface picks its own phrase by the public code and the period.
 */
class BookingResourceUnavailableException extends Exception
{
	public const PUBLIC_CODE = 'BOOKING_RESOURCE_UNAVAILABLE';

	/**
	 * The beginning travels raised to the current moment: the interface compares it with now to pick a phrase.
	 */
	public function __construct(int $resourceId, int $unavailableFrom, int $unavailableUntil)
	{
		parent::__construct(
			message: "Resource {$resourceId} is unavailable from {$unavailableFrom} until {$unavailableUntil}",
			code: self::CODE_BOOKING_RESOURCE_UNAVAILABLE,
		);

		$this
			->setPublicCode(self::PUBLIC_CODE)
			->setIsPublic(true)
			->setCustomData([
				'resourceId' => $resourceId,
				'unavailableFrom' => $unavailableFrom,
				'unavailableUntil' => $unavailableUntil,
			])
		;
	}
}
