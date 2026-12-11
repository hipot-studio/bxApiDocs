<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Overbooking;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Internals\Service\Time;
use DateInterval;

class OverlapPolicy
{
	private const CHECK_SHIFT_MINUTES = 1;
	private const MAX_ALLOWED_INTERSECTIONS_CNT = 1;
	private const NO_INTERSECTIONS_ALLOWED_CNT = 0;

	public function getIntersectionsList(
		Booking $booking,
		BookingCollection $intersectingBookingCollection,
		bool $canCreateNewIntersection,
	): IntersectionResult
	{
		$intersectionResult = new IntersectionResult();

		if ($intersectingBookingCollection->isEmpty())
		{
			return $intersectionResult;
		}

		$resourcesById = [];
		$maxIntersectionsCntByResource = [];
		foreach ($booking->getResourceCollection() as $resource)
		{
			$resourcesById[$resource->getId()] = $resource;
			$maxIntersectionsCntByResource[$resource->getId()] = $this->getMaxIntersectionsCnt(
				$resource,
				$canCreateNewIntersection,
			);
		}

		$datePeriodCollection = $booking->getEventDatePeriodCollection();
		foreach ($datePeriodCollection as $datePeriod)
		{
			foreach ($this->getProbeDatePeriods($datePeriod, $intersectingBookingCollection) as $currentDatePeriod)
			{
				$intersectionsCntByResource = array_fill_keys(array_keys($resourcesById), 0);

				foreach ($intersectingBookingCollection as $intersectingBooking)
				{
					if (!$intersectingBooking->doEventsIntersect($currentDatePeriod))
					{
						continue;
					}

					foreach ($intersectingBooking->getResourceCollection() as $intersectingBookingResource)
					{
						if (!isset($intersectionsCntByResource[$intersectingBookingResource->getId()]))
						{
							continue;
						}

						$intersectionsCntByResource[$intersectingBookingResource->getId()]++;
					}

					$intersectionResult->addBooking($intersectingBooking);

					foreach ($intersectionsCntByResource as $resourceId => $intersectionsCnt)
					{
						$maxIntersectionsCnt = $maxIntersectionsCntByResource[$resourceId];
						if ($intersectionsCnt <= $maxIntersectionsCnt)
						{
							continue;
						}

						if ($maxIntersectionsCnt === self::NO_INTERSECTIONS_ALLOWED_CNT)
						{
							$intersectionResult->setBlockingResource($resourcesById[$resourceId]);
						}

						return $intersectionResult->setIsSuccess(false);
					}
				}
			}
		}

		return $intersectionResult;
	}

	private function getMaxIntersectionsCnt(Resource $resource, bool $canCreateNewIntersection): int
	{
		if ($canCreateNewIntersection && !$resource->isOverbookingAllowed())
		{
			return self::NO_INTERSECTIONS_ALLOWED_CNT;
		}

		return self::MAX_ALLOWED_INTERSECTIONS_CNT;
	}

	/**
	 * The number of intersections grows only where an intersecting booking starts, so the first minute of the
	 * period and the minute of every such start hold every intersection the whole period has. Walking the period
	 * minute by minute costs as much as the booking is long and never finishes on a booking spanning years.
	 *
	 * @return DatePeriod[]
	 */
	private function getProbeDatePeriods(
		DatePeriod $datePeriod,
		BookingCollection $intersectingBookingCollection
	): array
	{
		$shifts = [0 => true];

		foreach ($intersectingBookingCollection as $intersectingBooking)
		{
			foreach ($intersectingBooking->getEventDatePeriodCollection() as $intersectingDatePeriod)
			{
				$shift = intdiv(
					$intersectingDatePeriod->getDateFrom()->getTimestamp() - $datePeriod->getDateFrom()->getTimestamp(),
					Time::SECONDS_IN_MINUTE,
				);

				if ($shift > 0)
				{
					$shifts[$shift] = true;
				}
			}
		}

		$shifts = array_keys($shifts);
		sort($shifts);

		$probeDatePeriods = [];
		foreach ($shifts as $shift)
		{
			$probeDatePeriod = new DatePeriod(
				$datePeriod->getDateFrom()->add(new DateInterval('PT' . $shift . 'M')),
				$datePeriod->getDateFrom()->add(
					new DateInterval('PT' . ($shift + self::CHECK_SHIFT_MINUTES) . 'M')
				),
			);

			if ($datePeriod->contains($probeDatePeriod))
			{
				$probeDatePeriods[] = $probeDatePeriod;
			}
		}

		return $probeDatePeriods;
	}
}
