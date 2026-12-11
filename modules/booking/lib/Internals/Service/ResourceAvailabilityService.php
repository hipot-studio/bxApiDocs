<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityLoader;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityService;
use Bitrix\Booking\Provider\OccupancyProvider;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Booking\BookingSelect;
use Bitrix\Booking\Provider\TimeProvider;
use DateTimeImmutable;
use DateInterval;

class ResourceAvailabilityService
{
	public function __construct(
		private readonly BookingRepositoryInterface $bookingRepository,
		private readonly OccupancyProvider $occupancyProvider = new OccupancyProvider(),
		private readonly ResourceUnavailabilityService $unavailabilityService = new ResourceUnavailabilityService(),
		private readonly ResourceUnavailabilityLoader $unavailabilityLoader = new ResourceUnavailabilityLoader(),
	)
	{
	}

	public function getAvailableDatePeriodForResourceCollection(
		DateTimeImmutable  $dateFrom,
		ResourceCollection $resourceCollection,
	): array
	{
		$this->unavailabilityLoader->load($resourceCollection);

		foreach ($resourceCollection as $resource)
		{
			$datePeriod = $this->getAvailableDatePeriodForResource($dateFrom, $resource);
			if ($datePeriod)
			{
				return [
					$datePeriod,
					$resource,
				];
			}
		}

		return [null, null];
	}

	public function getAvailableDatePeriodForResource(
		DateTimeImmutable $dateFrom,
		Resource $resource,
	): DatePeriod|null
	{
		$this->unavailabilityLoader->load(new ResourceCollection($resource));

		foreach ($resource->getSlotRanges() as $slotRange)
		{
			if (!in_array($dateFrom->format('D'), $slotRange->getWeekDays(), true))
			{
				continue;
			}

			$datePeriod = new DatePeriod(
				dateFrom: $dateFrom,
				dateTo: $dateFrom->add(new DateInterval('PT' . $slotRange->getSlotSize() . 'M')),
			);

			if (!$slotRange->makeDatePeriod($dateFrom)->contains($datePeriod))
			{
				continue;
			}

			if ($this->unavailabilityService->hits($datePeriod, $resource, time()))
			{
				continue;
			}

			$bookingCollection = $this->bookingRepository->getList(
				filter: new BookingFilter(
					[
						'RESOURCE_ID' => [
							$resource->getId(),
						],
						'WITHIN' => [
							'DATE_FROM' => $datePeriod->getDateFrom()->getTimestamp(),
							'DATE_TO' => $datePeriod->getDateTo()->getTimestamp(),
						],
					]
				),
				select: (new BookingSelect(['RESOURCES']))->prepareSelect(),
			);

			$isAnyBookingOverlapped = false;
			foreach ($bookingCollection as $booking)
			{
				if ($booking->doEventsIntersect($datePeriod))
				{
					$isAnyBookingOverlapped = true;

					break;
				}
			}
			if ($isAnyBookingOverlapped)
			{
				continue;
			}

			return $datePeriod;
		}

		return null;
	}

	public function getAvailableDatesForResourceCollection(
		DatePeriod $searchPeriod,
		ResourceCollection $resourceCollection,
		int|null $rescheduleBookingId = null,
	): array
	{
		$rescheduleBooking = $rescheduleBookingId ? $this->bookingRepository->getById($rescheduleBookingId) : null;

		$resourcesCollections = [];
		foreach ($resourceCollection as $resource)
		{
			$resourcesCollections[] = new ResourceCollection($resource);
		}

		$foundDatesResponse = (new TimeProvider())->getMultiResourceEachDayFirstOccurrence(
			resourceCollections: $resourcesCollections,
			eventCollection: $this->occupancyProvider->getOccupancy(
				resourceCollection: $resourceCollection,
				searchPeriod: $searchPeriod,
				excludeBookingId: $rescheduleBooking?->getId(),
			),
			searchDates: $searchPeriod->getDateTimeCollection(),
			sizeInMinutes: $rescheduleBooking?->getDatePeriod()?->diffMinutes(),
		);

		return array_map(
			static fn (DateTimeImmutable $date): string => $date->format('Y-m-d'),
			$foundDatesResponse['foundDates']->getItems(),
		);
	}

	public function getAvailableSlotsForResourceCollection(
		ResourceCollection $resourceCollection,
		DateTimeImmutable $date,
		int|null $rescheduleBookingId = null,
	): array
	{
		$this->unavailabilityLoader->load($resourceCollection);

		$from = $date->setTime(0, 0);
		$to = $from->add(new DateInterval('P1D'));

		$searchPeriod = new DatePeriod($from, $to);

		$foundSlots = [];
		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			$occurrencesDatePeriodCollection = (new TimeProvider())->getOccurrences(
				slotRanges: $resource->getSlotRanges(),
				bookingCollection: $this->occupancyProvider->getOccupancy(
					resourceCollection: new ResourceCollection($resource),
					searchPeriod: $searchPeriod,
					excludeBookingId: $rescheduleBookingId,
				),
				searchPeriod: $searchPeriod,
				stepSize: 30,
			);

			foreach ($occurrencesDatePeriodCollection as $occurrenceDatePeriod)
			{
				if ($occurrenceDatePeriod->getDateFrom()->getTimestamp() < time())
				{
					continue;
				}

				$foundSlots[$occurrenceDatePeriod->getDateFrom()->format('H:i')] = true;
			}
		}

		$slots = array_keys($foundSlots);
		sort($slots);

		return $slots;
	}

	public function isRescheduleAvailableForBookingResources(
		ResourceCollection $resourceCollection,
		DatePeriod $datePeriod,
		int $bookingId,
	): bool
	{
		$this->unavailabilityLoader->load($resourceCollection);

		// the same rule the write path applies: one closed resource refuses the whole booking
		if ($this->unavailabilityService->hitsAny($datePeriod, $resourceCollection, time()))
		{
			return false;
		}

		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			foreach ($resource->getSlotRanges() as $slotRange)
			{
				$dateFrom = $datePeriod->getDateFrom();
				if (!in_array($datePeriod->getDateFrom()->format('D'), $slotRange->getWeekDays(), true))
				{
					continue;
				}

				if (!$slotRange->makeDatePeriod($dateFrom)->contains($datePeriod))
				{
					continue;
				}

				$bookingCollection = $this->bookingRepository->getList(
					filter: new BookingFilter([
						'RESOURCE_ID' => [
							$resource->getId(),
						],
						'WITHIN' => [
							'DATE_FROM' => $datePeriod->getDateFrom()->getTimestamp(),
							'DATE_TO' => $datePeriod->getDateTo()->getTimestamp(),
						],
						'!ID' => $bookingId,
					]),
					select: (new BookingSelect(['RESOURCES']))->prepareSelect(),
				);

				$isAnyBookingOverlapped = false;
				foreach ($bookingCollection as $booking)
				{
					if ($booking->doEventsIntersect($datePeriod))
					{
						$isAnyBookingOverlapped = true;

						break;
					}
				}
				if ($isAnyBookingOverlapped)
				{
					continue;
				}

				return true;
			}
		}

		return false;
	}
}
