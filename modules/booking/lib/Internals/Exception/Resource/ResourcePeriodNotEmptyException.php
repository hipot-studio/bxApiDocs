<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\Resource;

use Bitrix\Booking\Internals\Exception\Exception;

/**
 * The message never reaches a person: the interface picks its own phrase by the public code.
 */
class ResourcePeriodNotEmptyException extends Exception
{
	public const PUBLIC_CODE = 'BOOKING_RESOURCE_PERIOD_NOT_EMPTY';

	public function __construct()
	{
		parent::__construct(
			message: 'The resource can not be disabled. There are bookings within the period.',
			code: self::CODE_RESOURCE_SET_UNAVAILABILITY,
		);

		$this
			->setPublicCode(self::PUBLIC_CODE)
			->setIsPublic(true)
		;
	}
}
