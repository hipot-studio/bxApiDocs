<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Bizproc;

use Bitrix\Bizproc\Starter\Result\StartResult;
use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Internals\Repository\BookingRepositoryInterface;

final class BookingTriggerStarter
{
	public function __construct(
		private readonly BookingRepositoryInterface $bookingRepository,
		private readonly ProcessStarter $starter,
	)
	{
	}

	/**
	 * @return string[] messages of the errors of the start; a refusal of a trigger filter is not one.
	 */
	public function created(int $bookingId, array $snapshot, int $userId, bool $isOverbooking): array
	{
		return $this->start(BookingTriggerEvent::CODE_CREATED, $bookingId, $snapshot, $userId, [
			BookingTriggerEvent::PARAM_IS_OVERBOOKING => $isOverbooking,
		]);
	}

	/**
	 * @return string[]
	 */
	public function updated(int $bookingId, array $snapshot, array $previousSnapshot, int $userId): array
	{
		return $this->start(BookingTriggerEvent::CODE_UPDATED, $bookingId, $snapshot, $userId, [
			BookingTriggerEvent::PARAM_PREVIOUS_BOOKING => $this->toDocumentValues($previousSnapshot),
		]);
	}

	/**
	 * @return string[]
	 */
	public function statusChanged(int $bookingId, array $snapshot, int $userId, string $status): array
	{
		return $this->start(BookingTriggerEvent::CODE_STATUS_CHANGED, $bookingId, $snapshot, $userId, [
			BookingTriggerEvent::PARAM_STATUS => $status,
		]);
	}

	/**
	 * A cancellation carries no snapshot: the booking is read back, deleted rows included.
	 *
	 * @return string[]
	 */
	public function canceled(int $bookingId, int $userId, string $source): array
	{
		if (!$this->starter->supportsEvent(BookingTriggerEvent::CODE_CANCELED))
		{
			return [];
		}

		$booking = BookingDocument::readBooking($this->bookingRepository, $bookingId);
		if ($booking === null)
		{
			return [];
		}

		return $this->startEvent(
			BookingTriggerEvent::CODE_CANCELED,
			$bookingId,
			$this->resolveInitiator($userId, $booking),
			[
				BookingTriggerEvent::PARAM_BOOKING => BookingDocument::getDocumentValues($booking),
				BookingTriggerEvent::PARAM_SOURCE => $source,
			],
		);
	}

	/**
	 * @return string[]
	 */
	private function start(string $code, int $bookingId, array $snapshot, int $userId, array $extra): array
	{
		if (!$this->starter->supportsEvent($code))
		{
			return [];
		}

		if ($snapshot === [])
		{
			return [];
		}

		$booking = Booking::mapFromArray($snapshot);

		return $this->startEvent(
			$code,
			$bookingId,
			$this->resolveInitiator($userId, $booking),
			[
				BookingTriggerEvent::PARAM_BOOKING => BookingDocument::getDocumentValues($booking),
				...$extra,
			],
		);
	}

	/**
	 * A process acts with the rights of its initiator, and the public confirmation page runs under no
	 * portal user, so the booking names one itself: its author, then the owner of its resource.
	 */
	private function resolveInitiator(int $userId, Booking $booking): int
	{
		if ($userId > 0)
		{
			return $userId;
		}

		$authorId = (int)$booking->getCreatedBy();
		if ($authorId > 0)
		{
			return $authorId;
		}

		foreach ($booking->getResourceCollection() as $resource)
		{
			$ownerId = (int)$resource->getCreatedBy();
			if ($ownerId > 0)
			{
				return $ownerId;
			}
		}

		return 0;
	}

	/**
	 * @return string[]
	 */
	private function startEvent(string $code, int $bookingId, int $userId, array $parameters): array
	{
		$result = $this->starter->startEvent(
			$code,
			[BookingTriggerEvent::PARAM_BOOKING_ID => $bookingId, ...$parameters],
			$userId,
			$bookingId,
		);

		return $this->unexpectedErrors($result);
	}

	/**
	 * A trigger refuses a booking its filter does not accept, and that refusal reaches the result as an
	 * error of its own code: it is the normal outcome of an event no template waits for.
	 *
	 * @return string[]
	 */
	private function unexpectedErrors(StartResult $result): array
	{
		$messages = [];

		foreach ($result->getErrors() as $error)
		{
			if (!str_starts_with((string)$error->getCode(), BookingTriggerEvent::FILTER_REFUSAL_CODE_PREFIX))
			{
				$messages[] = $error->getMessage();
			}
		}

		return $messages;
	}

	/**
	 * A snapshot of the journal carries the whole booking, personal data of its clients included, and
	 * the parameters of an event are stored in the serialized process. Only the published fields of
	 * the document travel that far.
	 */
	private function toDocumentValues(array $snapshot): array
	{
		return $snapshot === [] ? [] : BookingDocument::getDocumentValues(Booking::mapFromArray($snapshot));
	}
}
