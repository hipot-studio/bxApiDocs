<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Yandex;

use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Exception\Yandex\InternalErrorException;
use Bitrix\Booking\Internals\Exception\Yandex\ResourceNotFoundException;
use Bitrix\Booking\Internals\Exception\Yandex\ServiceNotFoundException;
use Bitrix\Booking\Internals\Integration\Catalog\ServiceSkuProvider;
use Bitrix\Booking\Internals\Integration\Catalog\SkuProviderConfig;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Service\Yandex\Dto\Api\Collection\AvailableDateCollection;
use Bitrix\Booking\Internals\Service\Yandex\Dto\Api\Item\AvailableDate;
use Bitrix\Booking\Provider\OccupancyProvider;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;
use Bitrix\Booking\Provider\TimeProvider;
use DateTimeImmutable;
use DateTimeZone;

class AvailableDatesProvider
{
	public function __construct(
		private readonly CompanyRepository $companyRepository,
		private readonly ResourceRepositoryInterface $resourceRepository,
		private readonly OccupancyProvider $occupancyProvider,
		private readonly ServiceSkuProvider $serviceSkuProvider,
		private readonly TimeProvider $timeProvider
	)
	{
	}

	public function getAvailableDates(
		string $companyId,
		array $serviceIds,
		string $dateFrom,
		string $dateTo,
		string|null $resourceId = null,
	): AvailableDateCollection
	{
		$company = $this->companyRepository->getById($companyId);
		if (!$company)
		{
			throw new InternalErrorException('Company not found');
		}

		$resourceId = $resourceId !== null ? (int)$resourceId : null;
		$serviceIds = array_unique(array_map('intval', $serviceIds));

		if ($resourceId !== null)
		{
			$resource = $this->resourceRepository->getById($resourceId);
			if ($resource === null)
			{
				throw new ResourceNotFoundException();
			}
		}

		if (!empty($serviceIds))
		{
			$skus = $this->serviceSkuProvider->get(
				$serviceIds,
				new SkuProviderConfig(onlyActiveAndAvailable: true),
			);
			if (count($skus) !== count($serviceIds))
			{
				throw new ServiceNotFoundException();
			}
		}

		$resourceCollection = $this->getResources($serviceIds, $resourceId);
		if ($resourceCollection->isEmpty())
		{
			return new AvailableDateCollection();
		}

		$timezone = $company->getTimezone();

		$todayFrom = new DateTimeImmutable('today midnight', new DateTimeZone($timezone));
		$from = DateTimeImmutable::createFromFormat(
			'Y-m-d H:i:s',
			$dateFrom . ' 00:00:00',
			new DateTimeZone($timezone)
		);
		$from = max($todayFrom, $from);

		$to = DateTimeImmutable::createFromFormat(
			'Y-m-d H:i:s',
			$dateTo . ' 00:00:00',
			new DateTimeZone($timezone)
		);

		$searchPeriod = new DatePeriod($from, $to->modify('+1 day'));

		$bookingCollection = $this->occupancyProvider->getOccupancy(
			resourceCollection: $resourceCollection,
			searchPeriod: $searchPeriod,
		);

		return $this->findAvailableDates($resourceCollection, $bookingCollection, $searchPeriod);
	}

	private function getResources(array $serviceIds, int|null $resourceId): ResourceCollection
	{
		$resourceFilter = [
			'WITH_SKUS_YANDEX' => true,
			'HAS_SKUS_YANDEX' => $serviceIds,
			'SHORT_SLOTS_ONLY' => true,
			'AVAILABLE_ONLY' => true,
		];

		if ($resourceId !== null)
		{
			$resourceFilter['ID'] = $resourceId;
		}

		return $this->resourceRepository->getList(
			filter: new ResourceFilter($resourceFilter),
			// the unavailability of a resource is read off the entity, so its data block is selected
			select: (new ResourceSelect(['SETTINGS', 'DATA']))->prepareSelect(),
		);
	}

	private function findAvailableDates(
		ResourceCollection $resourceCollection,
		BookingCollection $bookingCollection,
		DatePeriod $searchPeriod,
	): AvailableDateCollection
	{
		$resourceCollections = [];
		foreach ($resourceCollection as $resource)
		{
			$resourceCollections[] = new ResourceCollection($resource);
		}

		$foundDatesResponse = $this->timeProvider->getMultiResourceEachDayFirstOccurrence(
			resourceCollections: $resourceCollections,
			eventCollection: $bookingCollection,
			searchDates: $searchPeriod->getDateTimeCollection(),
		);

		$availableDateCollection = new AvailableDateCollection();
		foreach ($foundDatesResponse['foundDates'] as $date)
		{
			$availableDateCollection->add(
				new AvailableDate($date->format('Y-m-d'))
			);
		}

		return $availableDateCollection;
	}
}
