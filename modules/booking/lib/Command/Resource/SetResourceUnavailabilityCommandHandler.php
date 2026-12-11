<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Resource;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\Resource\ResourcePeriodNotEmptyException;
use Bitrix\Booking\Internals\Exception\Resource\SetResourceUnavailabilityException;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Repository\TransactionHandlerInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalServiceInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityService;
use Bitrix\Booking\Service\BookingFeature;

class SetResourceUnavailabilityCommandHandler
{
	private ResourceRepositoryInterface $resourceRepository;
	private BookingRepositoryInterface $bookingRepository;
	private ResourceUnavailabilityService $unavailabilityService;
	private JournalServiceInterface $journalService;
	private TransactionHandlerInterface $transactionHandler;

	public function __construct()
	{
		$this->resourceRepository = Container::getResourceRepository();
		$this->bookingRepository = Container::getBookingRepository();
		$this->unavailabilityService = Container::getResourceUnavailabilityService();
		$this->journalService = Container::getJournalService();
		$this->transactionHandler = Container::getTransactionHandler();
	}

	public function __invoke(SetResourceUnavailabilityCommand $command): Entity\Resource\Resource
	{
		$this->checkFeatures();

		$now = time();

		if ($command->unavailableUntil !== null)
		{
			$this->unavailabilityService->checkPeriodIsWithinBounds(
				$command->unavailableFrom,
				$command->unavailableUntil,
				$now,
			);
		}

		return $this->transactionHandler->handle(
			fn: function() use ($command, $now) {
				$currentResource = $this->resourceRepository->getById($command->resourceId);
				if (!$currentResource || $currentResource->isDeleted())
				{
					throw new SetResourceUnavailabilityException('Resource not found');
				}

				// worked out against the period still stored on the resource, so before it is overwritten
				$periodToExamine = $command->unavailableUntil === null
					? null
					: $this->unavailabilityService->getPeriodToExamine(
						$currentResource,
						$command->unavailableFrom,
						$command->unavailableUntil,
						$now,
					)
				;

				// a beginning without an end means nothing, so lifting clears both boundaries
				$currentResource
					->setUnavailableFrom($command->unavailableUntil === null ? null : $command->unavailableFrom)
					->setUnavailableUntil($command->unavailableUntil)
				;

				$updatedResource = $this->resourceRepository->getById(
					$this->resourceRepository->save($currentResource),
				);
				if (!$updatedResource)
				{
					throw new SetResourceUnavailabilityException();
				}

				if (!$command->force)
				{
					$this->checkNoBookingsInPeriod($command->resourceId, $periodToExamine);
				}

				$this->journalService->append(
					new JournalEvent(
						entityId: $updatedResource->getId(),
						type: JournalType::ResourceUpdated,
						data: $this->buildResourceUpdatedData($command, $updatedResource),
					),
				);

				return $updatedResource;
			},
			errType: SetResourceUnavailabilityException::class,
		);
	}

	/**
	 * The journal processor restores an UpdateResourceCommand out of the payload, so its shape comes from there.
	 */
	private function buildResourceUpdatedData(
		SetResourceUnavailabilityCommand $command,
		Entity\Resource\Resource $updatedResource,
	): array
	{
		$updateCommand = new UpdateResourceCommand(
			updatedBy: $command->updatedBy,
			resource: $updatedResource,
		);

		return [
			...$updateCommand->toArray(),
			'currentUserId' => $command->updatedBy,
			// this command moves the period only, never the sender channel of the resource
			'senderSettingsChanged' => false,
		];
	}

	/**
	 * Asked after the write and in the same transaction: a booking made at the same time cannot slip between.
	 */
	private function checkNoBookingsInPeriod(int $resourceId, Entity\DatePeriod|null $period): void
	{
		if ($period === null)
		{
			return;
		}

		$bookingIds = $this->bookingRepository->getIdsOfResourceInPeriod(
			resourceId: $resourceId,
			from: $period->getDateFrom()->getTimestamp(),
			to: $period->getDateTo()->getTimestamp(),
			limit: 1,
		);

		if ($bookingIds !== [])
		{
			throw new ResourcePeriodNotEmptyException();
		}
	}

	private function checkFeatures(): void
	{
		if (!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_BOOKING))
		{
			throw new Exception('Feature is not available');
		}
	}
}
