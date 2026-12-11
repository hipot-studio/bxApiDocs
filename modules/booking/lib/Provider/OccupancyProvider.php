<?php

declare(strict_types=1);

namespace Bitrix\Booking\Provider;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityLoader;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityService;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Booking\BookingSelect;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Bookings of the period plus the stretch each closed resource is unavailable for, one not yet begun included.
 * Reading the booking repository instead silently drops the unavailability from a free time calculation.
 */
class OccupancyProvider
{
	private BookingRepositoryInterface $bookingRepository;
	private ResourceRepositoryInterface $resourceRepository;
	private ResourceUnavailabilityService $unavailabilityService;
	private ResourceUnavailabilityLoader $unavailabilityLoader;

	public function __construct(
		BookingRepositoryInterface|null $bookingRepository = null,
		ResourceRepositoryInterface|null $resourceRepository = null,
		ResourceUnavailabilityService|null $unavailabilityService = null,
		ResourceUnavailabilityLoader|null $unavailabilityLoader = null,
	)
	{
		$this->bookingRepository = $bookingRepository ?? Container::getBookingRepository();
		$this->resourceRepository = $resourceRepository ?? Container::getResourceRepository();
		$this->unavailabilityService = $unavailabilityService ?? Container::getResourceUnavailabilityService();
		$this->unavailabilityLoader = $unavailabilityLoader
			?? new ResourceUnavailabilityLoader($this->resourceRepository)
		;
	}

	public function getOccupancy(
		ResourceCollection $resourceCollection,
		DatePeriod $searchPeriod,
		int|null $excludeBookingId = null,
	): BookingCollection
	{
		if ($resourceCollection->isEmpty())
		{
			return new BookingCollection();
		}

		$occupancy = $this->getBookings($resourceCollection, $searchPeriod, $excludeBookingId);

		$this->unavailabilityLoader->load($resourceCollection);

		$now = time();
		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			$unavailablePeriod = $this->unavailabilityService->getUnavailablePeriod($resource, $now);
			if ($unavailablePeriod === null)
			{
				continue;
			}

			$clippedPeriod = $this->clip($unavailablePeriod, $searchPeriod);
			if ($clippedPeriod === null)
			{
				continue;
			}

			$occupancy->add($this->createUnavailabilityEvent($resource, $clippedPeriod));
		}

		return $occupancy;
	}

	public function getOccupancyByResourceIds(
		array $resourceIds,
		DatePeriod $searchPeriod,
		int|null $excludeBookingId = null,
	): BookingCollection
	{
		$resourceIds = array_map('intval', $resourceIds);
		if (empty($resourceIds))
		{
			return new BookingCollection();
		}

		$resourceCollection = $this->resourceRepository->getList(
			// a removed resource keeps its bookings, and they go on occupying the period
			filter: new ResourceFilter([
				'ID' => $resourceIds,
				'INCLUDE_DELETED' => true,
			]),
			select: (new ResourceSelect(['DATA']))->prepareSelect(),
		);

		return $this->getOccupancy($resourceCollection, $searchPeriod, $excludeBookingId);
	}

	private function getBookings(
		ResourceCollection $resourceCollection,
		DatePeriod $searchPeriod,
		int|null $excludeBookingId,
	): BookingCollection
	{
		$filter = [
			'RESOURCE_ID' => $resourceCollection->getEntityIds(),
			'WITHIN' => [
				'DATE_FROM' => $searchPeriod->getDateFrom()->getTimestamp(),
				'DATE_TO' => $searchPeriod->getDateTo()->getTimestamp(),
			],
		];

		if ($excludeBookingId)
		{
			$filter['!ID'] = $excludeBookingId;
		}

		return $this->bookingRepository->getList(
			filter: new BookingFilter($filter),
			select: (new BookingSelect(['RESOURCES']))->prepareSelect(),
		);
	}

	private function clip(DatePeriod $period, DatePeriod $searchPeriod): DatePeriod|null
	{
		$from = max($period->getDateFrom()->getTimestamp(), $searchPeriod->getDateFrom()->getTimestamp());
		$to = min($period->getDateTo()->getTimestamp(), $searchPeriod->getDateTo()->getTimestamp());

		if ($to <= $from)
		{
			return null;
		}

		return new DatePeriod($this->createMoment($from), $this->createMoment($to));
	}

	/**
	 * A synthetic occupancy element without an identifier: only the period and the resources are asked of it.
	 */
	private function createUnavailabilityEvent(Resource $resource, DatePeriod $period): Booking
	{
		return (new Booking())
			->setDatePeriod($period)
			->setResourceCollection(new ResourceCollection($resource))
		;
	}

	private function createMoment(int $timestamp): DateTimeImmutable
	{
		return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimestamp($timestamp);
	}
}
