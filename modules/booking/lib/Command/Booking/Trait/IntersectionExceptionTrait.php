<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Booking\Trait;

use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Service\BookingService;
use Bitrix\Booking\Internals\Service\Overbooking\IntersectionResult;

trait IntersectionExceptionTrait
{
	abstract protected function getBookingService(): BookingService;

	/**
	 * @param class-string<Exception> $errType
	 */
	private function createIntersectionException(IntersectionResult $intersectionResult, string $errType): Exception
	{
		$overbookingNotAllowedMessage = $this->getBookingService()->getOverbookingNotAllowedMessage(
			$intersectionResult,
		);
		if ($overbookingNotAllowedMessage !== null)
		{
			return (new $errType(
				$overbookingNotAllowedMessage,
				Exception::CODE_BOOKING_INTERSECTION,
			))->setIsPublic(true);
		}

		return new $errType(
			'Booking intersects with existing bookings: '
			. implode(', ', $intersectionResult->getBookingCollection()->getEntityIds()),
			Exception::CODE_BOOKING_INTERSECTION,
		);
	}
}
