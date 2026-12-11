<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Booking;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Entity\Booking\BookingDealFailReason;
use Bitrix\Booking\Entity\ExternalData\ItemType\CrmDealItemType;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Booking\BookingNotFoundException;
use Bitrix\Booking\Internals\Exception\Booking\DealCategoryNotFoundException;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\InvalidArgumentException;
use Bitrix\Booking\Internals\Exception\PermissionDenied;
use Bitrix\Booking\Internals\Integration\Crm\DealCreationResult;
use Bitrix\Booking\Internals\Integration\Crm\DealCreationTrigger;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\TransactionHandlerInterface;
use Bitrix\Booking\Internals\Service\BookingService;
use Bitrix\Booking\Internals\Service\DealForBookingService;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalServiceInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Provider\BookingProvider;
use Bitrix\Booking\Service\BookingFeature;

class CreateDealForBookingCommandHandler
{
	private readonly BookingRepositoryInterface $bookingRepository;
	private readonly TransactionHandlerInterface $transactionHandler;
	private readonly DealForBookingService $dealForBookingService;
	private readonly BookingService $bookingService;
	private readonly JournalServiceInterface $journalService;

	public function __construct()
	{
		$this->bookingRepository = Container::getBookingRepository();
		$this->transactionHandler = Container::getTransactionHandler();
		$this->dealForBookingService = Container::getDealForBookingService();
		$this->bookingService = Container::getBookingService();
		$this->journalService = Container::getJournalService();
	}

	public function __invoke(CreateDealForBookingCommand $command): Booking
	{
		$this->checkFeatures();

		$booking = $this->bookingRepository->getById(
			id: $command->bookingId,
			userId: $command->updatedBy,
		);

		if (!$booking)
		{
			throw new BookingNotFoundException();
		}

		return $this->transactionHandler->handle(
			fn: function () use ($booking, $command) {
				if (
					!$booking
						->getExternalDataCollection()
						->filterByType((new CrmDealItemType())->buildFilter())
						->isEmpty()
				)
				{
					throw new InvalidArgumentException('Deal is already linked to the booking');
				}

				$this->checkDealCreationResult(
					$this->dealForBookingService->createAndLinkDeal(
						$booking,
						$command->updatedBy,
						$command->categoryId,
						DealCreationTrigger::Manual,
					),
				);
				(new BookingProvider())->withExternalData(
					new BookingCollection($booking),
					$command->updatedBy,
					checkPermissions: false,
				);

				$this->journalService->append(
					new JournalEvent(
						entityId: $booking->getId(),
						type: JournalType::BookingUpdated,
						data: [
							'updatedBy' => $command->updatedBy,
							'allowOverbooking' => true,
							'booking' => $booking->toArray(),
							'currentUserId' => $command->updatedBy,
							'prevBooking' => $booking->toArray(),
							'isOverbooking' => $this->bookingService
								->checkIntersection(
									booking: $booking,
									allowOverbooking: true,
									canCreateNewIntersection: false,
								)
								->hasIntersections(),
						],
					),
				);

				return $booking;
			},
		);
	}

	/**
	 * A deal asked for by hand and not created is always an error of the action: the user pressed the button
	 * and nothing appeared. Only the wording differs, and only the missing funnel gets a code of its own.
	 */
	private function checkDealCreationResult(DealCreationResult $result): void
	{
		if ($result->isCreated())
		{
			return;
		}

		throw match ($result->getReason())
		{
			BookingDealFailReason::NoDealPermission, BookingDealFailReason::NoCategoryPermission
				=> new PermissionDenied('can not create deal'),
			BookingDealFailReason::CategoryNotFound
				=> new DealCategoryNotFoundException(),
			default
				=> new Exception('Deal has not been created'),
		};
	}

	private function checkFeatures(): void
	{
		if (!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_BOOKING))
		{
			throw new Exception('Feature is not available');
		}
	}
}
