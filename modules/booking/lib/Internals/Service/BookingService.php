<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Booking\BookingResourceUnavailableException;
use Bitrix\Booking\Internals\Exception\Booking\CreateBookingException;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Integration\Crm\DealCreationTrigger;
use Bitrix\Booking\Internals\Model\Enum\EntityType;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Service\Logger\EventLogger;
use Bitrix\Booking\Internals\Service\Logger\LogLevelEnum;
use Bitrix\Booking\Internals\Service\Overbooking\IntersectionResult;
use Bitrix\Booking\Internals\Service\Overbooking\OverlapPolicy;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityLoader;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityService;
use Bitrix\Booking\Provider\BookingProvider;
use Bitrix\Booking\Service\BookingFeature;
use Bitrix\Main\Localization\Loc;

class BookingService
{
	public function __construct(
		private readonly BookingRepositoryInterface $bookingRepository,
		private readonly ResourceService $resourceService,
		private readonly ClientService $clientService,
		private readonly BookingSkuService $skuService,
		private readonly ExternalDataService $externalDataService,
		private readonly OverlapPolicy $overbookingOverlapPolicy,
		private readonly DealForBookingService $dealForBookingService,
		private readonly BookingAutoConfirmService $bookingAutoConfirmService = new BookingAutoConfirmService(),
		private readonly ResourceUnavailabilityService $unavailabilityService = new ResourceUnavailabilityService(),
		private readonly ResourceUnavailabilityLoader $unavailabilityLoader = new ResourceUnavailabilityLoader(),
	)
	{
	}

	public function create(Entity\Booking\Booking $newBooking, int $userId): Entity\Booking\Booking
	{
		$newBooking->setCreatedBy($userId);
		$bookingId = $this->bookingRepository->save($newBooking);
		$bookingEntity = $this->bookingRepository->getById($bookingId);

		if (!$bookingEntity)
		{
			throw new CreateBookingException();
		}

		$this->resourceService->handleResourceRelations($bookingEntity, $newBooking->getResourceCollection());

		$this->clientService->handleClientRelations(
			$newBooking->getClientCollection(),
			$bookingEntity,
			EntityType::Booking,
		);

		$this->externalDataService->handleExternalDataRelations(
			$newBooking->getExternalDataCollection(),
			$newBooking->getClientCollection(),
			$bookingEntity,
			EntityType::Booking,
		);

		$bookingEntity->setSkuCollection($newBooking->getSkuCollection());
		$this->skuService->handleSkuRelations($bookingEntity, new Entity\Booking\BookingSkuCollection());
		$this->handlePayment($bookingEntity, $newBooking->getPayment());

		try
		{
			$this->dealForBookingService->createAndLinkDeal(
				$bookingEntity,
				$userId,
				trigger: DealCreationTrigger::Automatic,
			);
			(new BookingProvider())->withExternalData(
				new Entity\Booking\BookingCollection($bookingEntity),
				$userId,
				checkPermissions: false,
			);
		}
		catch (\Throwable $e)
		{
			// a deal is a consequence of a booking, not a condition of it: the booking stays saved
			(new EventLogger())->log(LogLevelEnum::Error, $e->getMessage());
		}

		return $bookingEntity;
	}

	public function buildFromWaitListItem(
		Entity\WaitListItem\WaitListItem $waitListItem,
		array $resources,
		array $datePeriod,
		int $createdBy,
		string|null $name = null,
		Entity\Booking\BookingSource|null $source = null,
	): Entity\Booking\Booking
	{
		$booking = new Entity\Booking\Booking();
		$booking
			->setCreatedBy($createdBy)
			->setName($name)
			->setClientCollection(
				new Entity\Client\ClientCollection(...$waitListItem->getClientCollection()->getCollectionItems())
			)
			->setExternalDataCollection(
				new Entity\ExternalData\ExternalDataCollection(
					...$waitListItem->getExternalDataCollection()->getCollectionItems()
				)
			)
			->setResourceCollection(Entity\Resource\ResourceCollection::mapFromArray($resources))
			->setDatePeriodFromArray($datePeriod)
			->setNote($waitListItem->getNote())
		;
		if ($source)
		{
			$booking->setSource($source);
		}

		return $booking;
	}

	public function checkBookingBeforeCreating(
		Entity\Booking\Booking $booking,
	): void
	{
		if ($booking->getResourceCollection()->isEmpty())
		{
			throw new Exception('Empty resource collection');
		}

		if ($booking->getDatePeriod() === null)
		{
			throw new Exception('Date period is not specified');
		}

		$this->ensureRecurrenceProducesOccurrences($booking);
		$this->ensureResourcesAreAvailable($booking);

		if ($this->bookingAutoConfirmService->shouldAutoConfirm($booking))
		{
			$booking->setConfirmed(true);
			$booking->setConfirmedAt(time());
		}
	}

	public function checkBookingBeforeUpdating(
		Entity\Booking\Booking $bookingBefore,
		Entity\Booking\Booking $bookingAfter,
	): void
	{
		$this->ensureNewResourcesAreNotDeleted($bookingBefore, $bookingAfter);
		$this->ensureDateChangeIsValidForDeletedResources($bookingBefore, $bookingAfter);
		$this->ensureRecurrenceProducesOccurrences($bookingAfter);
		$this->ensureResourcesAreAvailable($bookingAfter, $bookingBefore);

		if ($this->bookingAutoConfirmService->shouldRecalculateOnUpdate($bookingBefore, $bookingAfter))
		{
			$shouldBeConfirmed = $this->bookingAutoConfirmService->shouldAutoConfirm($bookingAfter);
			$bookingAfter->setConfirmed($shouldBeConfirmed);
			$bookingAfter->setConfirmedAt($shouldBeConfirmed ? time() : null);
		}
	}

	/**
	 * The same check again inside the transaction, over a period read under a lock: the earlier one races.
	 *
	 * @throws BookingResourceUnavailableException
	 */
	public function ensureResourcesStayAvailable(
		Entity\Booking\Booking $booking,
		Entity\Booking\Booking|null $bookingBefore = null,
	): void
	{
		$this->unavailabilityLoader->reloadUnderLock($booking->getResourceCollection());

		$this->ensureResourcesAreAvailable($booking, $bookingBefore);
	}

	public function checkIntersection(
		Entity\Booking\Booking $booking,
		bool $allowOverbooking,
		bool $canCreateNewIntersection,
	): IntersectionResult
	{
		if ($allowOverbooking)
		{
			$intersectionResult = $this->overbookingOverlapPolicy->getIntersectionsList(
				$booking,
				$this->bookingRepository->getIntersectionsList($booking),
				$canCreateNewIntersection,
			);
		}
		else
		{
			$intersectingBookings = $this->bookingRepository->getIntersectionsList($booking);

			$intersectionResult = (new IntersectionResult($intersectingBookings))
				->setIsSuccess($intersectingBookings->isEmpty());
		}

		if (
			!$intersectionResult->getBookingCollection()->isEmpty()
			&& !BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_OVERBOOKING)
		)
		{
			$intersectionResult->setIsSuccess(false);
		}

		return $intersectionResult;
	}

	public function getOverbookingNotAllowedMessage(IntersectionResult $intersectionResult): string|null
	{
		$blockingResource = $intersectionResult->getBlockingResource();
		if ($blockingResource === null)
		{
			return null;
		}

		return Loc::getMessage(
			'BOOKING_SERVICE_OVERBOOKING_NOT_ALLOWED_FOR_RESOURCE',
			['#RESOURCE_NAME#' => (string)$blockingResource->getName()],
		);
	}

	/**
	 * @throws Exception
	 */
	private function ensureNewResourcesAreNotDeleted(
		Entity\Booking\Booking $bookingBefore,
		Entity\Booking\Booking $bookingAfter,
	): void
	{
		$resourceIdsBefore = $bookingBefore->getResourceCollection()->getEntityIds();
		$resourcesAfter = $bookingAfter->getResourceCollection();

		foreach ($resourcesAfter as $resource)
		{
			$isNew = !in_array($resource->getId(), $resourceIdsBefore, true);

			if ($isNew && $resource->isDeleted())
			{
				throw new Exception("Resource {$resource->getId()} not found");
			}
		}
	}

	/**
	 * @throws Exception
	 */
	private function ensureDateChangeIsValidForDeletedResources(
		Entity\Booking\Booking $bookingBefore,
		Entity\Booking\Booking $bookingAfter,
	): void
	{
		$deletedResources = $bookingBefore->getResourceCollection()->getDeleted();
		if ($deletedResources->isEmpty())
		{
			return;
		}

		$bookingTimestampTo = (int)$bookingAfter->getDatePeriod()?->getDateTo()?->getTimestamp();
		$earliestDeletionTimestamp = (int)$deletedResources->getMinDeletedAt();

		if ($bookingTimestampTo >= $earliestDeletionTimestamp)
		{
			throw new Exception('There is a deleted resource at the time of booking completed');
		}
	}

	/**
	 * The time of the booking matters, not the current moment: tomorrow passes while next week is closed.
	 *
	 * @throws BookingResourceUnavailableException
	 */
	private function ensureResourcesAreAvailable(
		Entity\Booking\Booking $booking,
		Entity\Booking\Booking|null $bookingBefore = null,
	): void
	{
		$occupiedPeriod = $this->getOccupiedPeriod($booking);
		if ($occupiedPeriod === null)
		{
			return;
		}

		$now = time();
		$resourceCollection = $booking->getResourceCollection();

		if (!$this->unavailabilityService->hitsAny($occupiedPeriod, $resourceCollection, $now))
		{
			return;
		}

		if ($bookingBefore !== null && $this->occupationIsUnchanged($bookingBefore, $booking, $occupiedPeriod))
		{
			return;
		}

		// which of them is closed: the client shows the period out of the refusal
		/** @var Entity\Resource\Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			$unavailablePeriod = $this->unavailabilityService->getUnavailablePeriod($resource, $now);
			if (
				$unavailablePeriod === null
				|| !$this->unavailabilityService->hits($occupiedPeriod, $resource, $now)
			)
			{
				continue;
			}

			throw new BookingResourceUnavailableException(
				resourceId: (int)$resource->getId(),
				unavailableFrom: $unavailablePeriod->getDateFrom()->getTimestamp(),
				unavailableUntil: $unavailablePeriod->getDateTo()->getTimestamp(),
			);
		}
	}

	/**
	 * For a series this reaches to the end of the last occurrence - the stretch the storage keeps as DATE_MAX.
	 */
	private function getOccupiedPeriod(Entity\Booking\Booking $booking): Entity\DatePeriod|null
	{
		$datePeriod = $booking->getDatePeriod();
		if ($datePeriod === null)
		{
			return null;
		}

		$maxDate = $booking->getMaxDate();

		return $maxDate !== null && $maxDate > $datePeriod->getDateTo()
			? new Entity\DatePeriod($datePeriod->getDateFrom(), $maxDate)
			: $datePeriod
		;
	}

	/**
	 * An update that moves nothing must pass, or a booking caught inside a closed stretch is editable by nothing.
	 */
	private function occupationIsUnchanged(
		Entity\Booking\Booking $bookingBefore,
		Entity\Booking\Booking $bookingAfter,
		Entity\DatePeriod $periodAfter,
	): bool
	{
		$periodBefore = $this->getOccupiedPeriod($bookingBefore);

		return
			$periodBefore !== null
			&& $periodBefore->getDateFrom()->getTimestamp() === $periodAfter->getDateFrom()->getTimestamp()
			&& $periodBefore->getDateTo()->getTimestamp() === $periodAfter->getDateTo()->getTimestamp()
			&& $this->getSortedResourceIds($bookingBefore) === $this->getSortedResourceIds($bookingAfter)
		;
	}

	/**
	 * @return int[]
	 */
	private function getSortedResourceIds(Entity\Booking\Booking $booking): array
	{
		$ids = array_values($booking->getResourceCollection()->getEntityIds());
		sort($ids);

		return $ids;
	}

	/**
	 * @throws Exception
	 */
	private function ensureRecurrenceProducesOccurrences(Entity\Booking\Booking $booking): void
	{
		if (!$booking->getRrule() || $booking->getDatePeriod() === null)
		{
			return;
		}

		$until = $booking->getEventRrule()->getUntil();
		if ($until === null)
		{
			throw new Exception('Recurrence rule produces no occurrences');
		}
	}

	private function handlePayment(Entity\Booking\Booking $booking, Entity\Booking\BookingPayment|null $payment): void
	{
		return;

		if (!$payment)
		{
			return;
		}

		Container::getBookingPaymentRepository()->link($booking->getId(), $payment->getId());
		$booking->setPayment($payment);
	}

}
