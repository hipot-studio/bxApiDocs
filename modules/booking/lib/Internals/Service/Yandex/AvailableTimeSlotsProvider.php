<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Yandex;

use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Internals\Exception\Yandex\InternalErrorException;
use Bitrix\Booking\Internals\Exception\Yandex\ResourceNotFoundException;
use Bitrix\Booking\Internals\Exception\Yandex\ServiceNotFoundException;
use Bitrix\Booking\Internals\Integration\Catalog\ServiceSkuProvider;
use Bitrix\Booking\Internals\Integration\Catalog\SkuProviderConfig;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Service\Yandex\Dto\Api\Collection\AvailableTimeSlotCollection;
use Bitrix\Booking\Internals\Service\Yandex\Dto\Api\Item\AvailableTimeSlot;
use Bitrix\Booking\Provider\OccupancyProvider;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Provider\TimeProvider;
use DateTimeImmutable;
use DateTimeZone;
use DateInterval;
use DateTimeInterface;

class AvailableTimeSlotsProvider
{
	private const SEARCH_SLOT_STEP_SIZE_MINUTES = 30;

	public function __construct(
		private readonly CompanyRepository $companyRepository,
		private readonly ResourceRepositoryInterface $resourceRepository,
		private readonly OccupancyProvider $occupancyProvider,
		private readonly ServiceSkuProvider $serviceSkuProvider,
		private readonly TimeProvider $timeProvider,
	)
	{
	}

	public function getAvailableTimeSlots(
		string $companyId,
		array $serviceIds,
		string $date,
		string|null $resourceId = null,
	): AvailableTimeSlotCollection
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

		$resourceCollection = $this->resourceRepository->getList(
			filter: $this->makeResourceFilter($serviceIds, $resourceId),
			select: (new ResourceSelect())->prepareSelect(),
		);
		if ($resourceCollection->isEmpty())
		{
			return new AvailableTimeSlotCollection();
		}
		$searchPeriod = $this->makeSearchPeriod($company->getTimezone(), $date);

		$foundSlots = [];
		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			$occurrencesDatePeriodCollection = $this->timeProvider->getOccurrences(
				slotRanges: $resource->getSlotRanges(),
				bookingCollection: $this->occupancyProvider->getOccupancy(
					resourceCollection: new ResourceCollection($resource),
					searchPeriod: $searchPeriod,
				),
				searchPeriod: $searchPeriod,
				stepSize: self::SEARCH_SLOT_STEP_SIZE_MINUTES,
			);

			foreach ($occurrencesDatePeriodCollection as $occurrenceDatePeriod)
			{
				if ($occurrenceDatePeriod->getDateFrom()->getTimestamp() < time())
				{
					continue;
				}

				$foundSlots[$occurrenceDatePeriod->getDateFrom()->format(DateTimeInterface::ATOM)] = true;
			}
		}

		//@todo sort by time if yandex does not handle it
		$result = new AvailableTimeSlotCollection();
		foreach ($foundSlots as $foundSlot => $value)
		{
			$result->add(new AvailableTimeSlot($foundSlot));
		}

		return $result;
	}

	private function makeResourceFilter(
		array $serviceIds,
		int|null $resourceId = null
	): ResourceFilter
	{
		$resourceFilter = [
			'WITH_SKUS_YANDEX' => true,
			'HAS_SKUS_YANDEX' => $serviceIds,
			'SHORT_SLOTS_ONLY' => true,
			'AVAILABLE_ONLY' => true,
		];
		if ($resourceId !== null)
		{
			$resourceFilter['ID'] = (int)$resourceId;
		}

		return (new ResourceFilter($resourceFilter));
	}

	private function makeSearchPeriod(string $timezone, string $date): DatePeriod
	{
		$from = DateTimeImmutable::createFromFormat(
			'Y-m-d H:i:s',
			$date . ' 00:00:00',
			new DateTimeZone($timezone)
		);

		return new DatePeriod(
			dateFrom: $from,
			dateTo: $from->add(new DateInterval('P1D')),
		);
	}
}
