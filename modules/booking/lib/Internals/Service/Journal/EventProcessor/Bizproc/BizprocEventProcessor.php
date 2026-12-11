<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Journal\EventProcessor\Bizproc;

use Bitrix\Booking\Entity\Booking\BookingDeletionScenario;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingTriggerEvent;
use Bitrix\Booking\Internals\Integration\Bizproc\BookingTriggerStarter;
use Bitrix\Booking\Internals\Service\Journal\EventProcessor\AbstractEventProcessor;
use Bitrix\Booking\Internals\Service\Journal\EventProcessor\Booking\BookingStatusEnum;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\Logger\EventLogger;
use Bitrix\Booking\Internals\Service\Logger\LogLevelEnum;

final class BizprocEventProcessor extends AbstractEventProcessor
{
	private const DATA_BOOKING = 'booking';
	private const DATA_PREVIOUS_BOOKING = 'prevBooking';
	private const DATA_IS_OVERBOOKING = 'isOverbooking';
	private const DATA_SCENARIO = 'scenario';
	private const DATA_CURRENT_USER_ID = 'currentUserId';
	private const DATA_REMOVED_BY = 'removedBy';
	private const DATA_CREATED_BY = 'createdBy';

	public function __construct(
		private readonly BookingTriggerStarter $triggerStarter,
		private readonly EventLogger $logger,
	)
	{
	}

	public function processOne(JournalEvent $event): void
	{
		try
		{
			foreach ($this->dispatch($event) as $message)
			{
				$this->logger->log(LogLevelEnum::Error, $message);
			}
		}
		catch (\Throwable $exception)
		{
			$this->logger->log(LogLevelEnum::Error, $exception->getMessage());
		}
	}

	/**
	 * A client cancellation writes both BookingCanceled and BookingDeleted from the same handler, so
	 * the cancellation trigger listens to the deletion alone and the cancellation feeds the status one:
	 * otherwise a single cancellation starts the same process twice.
	 *
	 * @return string[] messages of the errors of the start
	 */
	private function dispatch(JournalEvent $event): array
	{
		$bookingId = $event->entityId;
		$userId = $this->resolveUserId($event);

		return match ($event->type)
		{
			JournalType::BookingAdded => $this->triggerStarter->created(
				$bookingId,
				$this->readSnapshot($event, self::DATA_BOOKING),
				$userId,
				(bool)($event->data[self::DATA_IS_OVERBOOKING] ?? false),
			),
			JournalType::BookingUpdated => $this->triggerStarter->updated(
				$bookingId,
				$this->readSnapshot($event, self::DATA_BOOKING),
				$this->readSnapshot($event, self::DATA_PREVIOUS_BOOKING),
				$userId,
			),
			JournalType::BookingDeleted => $this->triggerStarter->canceled(
				$bookingId,
				$userId,
				$this->resolveCancellationSource($event),
			),
			JournalType::BookingCanceled,
			JournalType::BookingConfirmed,
			JournalType::BookingUnconfirmed,
			JournalType::BookingComingSoonNotificationSent,
			JournalType::BookingDelayedCounterActivated,
			JournalType::BookingConfirmCounterActivated => $this->triggerStarter->statusChanged(
				$bookingId,
				$this->readSnapshot($event, self::DATA_BOOKING),
				$userId,
				$this->resolveStatus($event),
			),
			default => [],
		};
	}

	private function readSnapshot(JournalEvent $event, string $key): array
	{
		$snapshot = $event->data[$key] ?? null;

		return is_array($snapshot) ? $snapshot : [];
	}

	private function resolveCancellationSource(JournalEvent $event): string
	{
		$scenario = BookingDeletionScenario::tryFrom((string)($event->data[self::DATA_SCENARIO] ?? ''));

		return BookingDeletionScenario::isClientDeletion($scenario)
			? BookingStatusEnum::CanceledByClient->value
			: BookingTriggerEvent::SOURCE_REMOVED
		;
	}

	private function resolveStatus(JournalEvent $event): string
	{
		return match ($event->type)
		{
			JournalType::BookingConfirmed => (int)($event->data[self::DATA_CURRENT_USER_ID] ?? 0) > 0
				? BookingStatusEnum::ConfirmedByManager->value
				: BookingStatusEnum::ConfirmedByClient->value,
			JournalType::BookingUnconfirmed => BookingTriggerEvent::STATUS_UNCONFIRMED,
			JournalType::BookingCanceled => BookingStatusEnum::CanceledByClient->value,
			JournalType::BookingComingSoonNotificationSent => BookingStatusEnum::ComingSoon->value,
			JournalType::BookingDelayedCounterActivated => BookingStatusEnum::DelayedCounterActivated->value,
			JournalType::BookingConfirmCounterActivated => BookingStatusEnum::ConfirmCounterActivated->value,
		};
	}

	private function resolveUserId(JournalEvent $event): int
	{
		foreach ([self::DATA_CURRENT_USER_ID, self::DATA_REMOVED_BY, self::DATA_CREATED_BY] as $key)
		{
			$userId = (int)($event->data[$key] ?? 0);
			if ($userId > 0)
			{
				return $userId;
			}
		}

		return 0;
	}
}
