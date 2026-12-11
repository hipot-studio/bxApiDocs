<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Command\Booking\ConfirmBookingCommand;
use Bitrix\Booking\Command\Booking\CreateBookingFromWaitListItemCommand;
use Bitrix\Booking\Command\Booking\CreateDealForBookingCommand;
use Bitrix\Booking\Command\Booking\UnconfirmBookingCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Command\Booking\AddBookingCommand;
use Bitrix\Booking\Command\Booking\RemoveBookingCommand;
use Bitrix\Booking\Command\Booking\UpdateBookingCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Provider\BookingProvider;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\Booking\BookingSelect;
use Bitrix\Booking\Provider\Params\Booking\BookingSort;
use Bitrix\Booking\Provider\Params\GridParams;
use Bitrix\Booking\Provider\ResourceProvider;
use Bitrix\Booking\Service\BookingFeature;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\UI\PageNavigation;

class Booking extends BaseController
{
	public function listAction(
		PageNavigation $navigation,
		array $filter = [],
		array $sort = [],
		array $select = [],
		bool $withCounters = false,
		bool $withClientData = false,
		bool $withExternalData = false,
		bool $withSkus = false,
	): Entity\Booking\BookingCollection
	{
		if (isset($filter['WITHIN']['DATE_FROM'], $filter['WITHIN']['DATE_TO']))
		{
			$navigation->allowAllRecords(true);
		}
		$navigation->initFromUri();

		$userId = (int)CurrentUser::get()->getId();
		$provider = new BookingProvider();

		$bookings = $provider->getList(
			new GridParams(
				limit: $navigation->getLimit(),
				offset: $navigation->getOffset(),
				filter: new BookingFilter($filter),
				sort: new BookingSort($sort),
				select: new BookingSelect($select),
			),
			userId: $userId,
		);

		if ($withCounters)
		{
			$provider->withCounters($bookings, $userId);
		}

		if ($withClientData)
		{
			$provider->withClientsData($bookings, $userId);
		}

		if ($withExternalData)
		{
			$provider->withExternalData($bookings, $userId);
		}

		if ($withSkus)
		{
			$provider->withSkus($bookings);

			$resourcesCollection = new Entity\Resource\ResourceCollection();
			/** @var Entity\Booking\Booking $booking */
			foreach ($bookings as $booking)
			{
				foreach ($booking->getResourceCollection() as $resource)
				{
					$resourcesCollection->add($resource);
				}
			}
			(new ResourceProvider())->withSkus($resourcesCollection);
		}

		return $bookings;
	}

	public function getAction(int $id): Entity\Booking\Booking|null
	{
		try
		{
			return (new BookingProvider())->getById(
				userId: (int)CurrentUser::get()->getId(),
				id: $id,
			);
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

			return null;
		}
	}

	public function getIntersectionsListAction(array $booking): Entity\Booking\BookingCollection|null
	{
		try
		{
			return (new BookingProvider())->getIntersectionsList(
				userId: (int)CurrentUser::get()->getId(),
				booking: Entity\Booking\Booking::mapFromArray($booking),
			);
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

			return null;
		}
	}

	public function addAction(array $booking): Entity\Booking\Booking|null
	{
		try
		{
			$booking = Entity\Booking\Booking::mapFromArray($booking);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		if (
			!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_MULTI_RESOURCE_BOOKING)
			&& $booking->getResourceCollection()->count() > 1
		)
		{
			$this->addError(new Error('Multi-resource booking feature is not available'));

			return null;
		}

		$userId = (int)CurrentUser::get()->getId();
		$addBookingCommand = new AddBookingCommand(
			createdBy: $userId,
			booking: $booking,
			allowOverbooking: true,
		);

		$result = $this->runCommand($addBookingCommand);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getBookingForResponse($result->getBooking(), $userId);
	}

	public function addListAction(array $bookingList): Entity\Booking\BookingCollection|null
	{
		$userId = (int)CurrentUser::get()->getId();
		$collection = new Entity\Booking\BookingCollection();
		$errors = [];

		foreach ($bookingList as $fields)
		{
			try
			{
				$booking = Entity\Booking\Booking::mapFromArray($fields);
			}
			catch (Exception $exception)
			{
				$errors[] = ErrorBuilder::buildFromException($exception);

				continue;
			}

			if (
				!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_MULTI_RESOURCE_BOOKING)
				&& $booking->getResourceCollection()->count() > 1
			)
			{
				$errors[] = new Error('Multi-resource booking feature is not available');

				continue;
			}

			$addBookingCommand = new AddBookingCommand(
				createdBy: $userId,
				booking: $booking,
				allowOverbooking: true,
			);

			$result = $this->runCommand($addBookingCommand);
			if (!$result->isSuccess())
			{
				array_push($errors, ...$result->getErrors());

				continue;
			}

			$createdBooking = $result->getBooking();
			if ($createdBooking)
			{
				$collection->add($createdBooking);
			}
		}

		/**
		 * A batch where at least one booking was created stays a success: the client drops the data of
		 * a response that carries errors, and the bookings already created would go with it.
		 */
		if ($collection->isEmpty())
		{
			$this->addErrors($errors);

			return $collection;
		}

		return $this->getBookingsForResponse($collection, $userId);
	}

	public function updateAction(array $booking): Entity\Booking\Booking|null
	{
		if (empty($booking['id']))
		{
			$this->addError(ErrorBuilder::build('Booking identifier is not specified.'));

			return null;
		}

		$entity = Container::getBookingRepository()->getById((int)$booking['id']);
		if (!$entity)
		{
			$this->addError(ErrorBuilder::build('Booking has not been found.'));

			return null;
		}

		try
		{
			$booking = Entity\Booking\Booking::mapFromArray([
				...$entity->toArray(),
				...$booking,
			]);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		if (
			!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_MULTI_RESOURCE_BOOKING)
			&& $booking->getResourceCollection()->count() > 1
		)
		{
			$this->addError(new Error('Multi-resource booking feature is not available'));

			return null;
		}

		$userId = (int)CurrentUser::get()->getId();
		$command = new UpdateBookingCommand(
			updatedBy: $userId,
			booking: $booking,
			allowOverbooking: true,
		);

		$result = $this->runCommand($command);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getBookingForResponse($result->getBooking(), $userId);
	}

	public function canChangeDateAction(int $bookingId, int $dateFromTs, int $dateToTs): bool|null
	{
		try
		{
			return Container::getDateChangeAvailabilityService()->canChangeDate(
				bookingId: $bookingId,
				dateFromTs: $dateFromTs,
				dateToTs: $dateToTs,
			);
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

			return null;
		}
	}

	public function deleteAction(int $id): array|null
	{
		$command = new RemoveBookingCommand(
			id: $id,
			removedBy: (int)CurrentUser::get()->getId(),
			scenario: Entity\Booking\BookingDeletionScenario::Manager,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	public function deleteListAction(array $ids): array
	{
		foreach ($ids as $id)
		{
			$command = new RemoveBookingCommand(
				id: $id,
				removedBy: (int)CurrentUser::get()->getId(),
				scenario: Entity\Booking\BookingDeletionScenario::Manager,
			);

			$command->run();
		}

		return [];
	}

	public function createFromWaitListItemAction(
		CurrentUser $currentUser,
		int $waitListItemId,
		array $resources,
		array $datePeriod,
	): Entity\Booking\Booking|null
	{
		if (
			!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_MULTI_RESOURCE_BOOKING)
			&& count($resources) > 1
		)
		{
			$this->addError(new Error('Multi-resource booking feature is not available'));

			return null;
		}

		$userId = (int)$currentUser->getId();
		$createFromWaitListItemCommand = new CreateBookingFromWaitListItemCommand(
			waitListItemId: $waitListItemId,
			resources: $resources,
			datePeriod: $datePeriod,
			createdBy: $userId,
			allowOverbooking: true,
		);

		$result = $this->runCommand($createFromWaitListItemCommand);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getBookingForResponse($result->getBooking(), $userId);
	}

	public function confirmAction(int $id, bool $isConfirmed): Entity\Booking\Booking|null
	{
		$userId = (int)CurrentUser::get()->getId();
		$command = $isConfirmed
			? new ConfirmBookingCommand(id: $id, updatedBy: $userId)
			: new UnconfirmBookingCommand(id: $id, updatedBy: $userId)
		;

		$result = $this->runCommand($command);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getBookingForResponse($result->getBooking(), $userId);
	}

	public function createDealAction(
		CurrentUser $currentUser,
		int $bookingId,
		int|null $categoryId = null,
	): Entity\Booking\Booking|null
	{
		$userId = (int)$currentUser->getId();
		$createDealForBookingCommand = new CreateDealForBookingCommand(
			bookingId: $bookingId,
			updatedBy: $userId,
			categoryId: $categoryId,
		);

		$result = $this->runCommand($createDealForBookingCommand);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getBookingForResponse($result->getBooking(), $userId);
	}

	/**
	 * The command hands back the booking with crm data loaded without a rights check, so the response
	 * reads it anew with the rights of the user and keeps the counters the command answered with.
	 */
	private function getBookingForResponse(
		Entity\Booking\Booking $commandBooking,
		int $userId,
	): Entity\Booking\Booking|null
	{
		$booking = $this
			->getBookingsForResponse(new Entity\Booking\BookingCollection($commandBooking), $userId)
			->getFirstCollectionItem()
		;
		if (!$booking)
		{
			$this->addError(ErrorBuilder::build('Booking has not been found.'));

			return null;
		}

		return $booking;
	}

	/**
	 * Bookings gone before the read are skipped.
	 */
	private function getBookingsForResponse(
		Entity\Booking\BookingCollection $commandBookings,
		int $userId,
	): Entity\Booking\BookingCollection
	{
		$bookings = (new BookingProvider())->getByIds(
			userId: $userId,
			ids: $commandBookings->getEntityIds(),
			withCounters: false,
		);

		$orderedBookings = new Entity\Booking\BookingCollection();
		/** @var Entity\Booking\Booking $commandBooking */
		foreach ($commandBookings as $commandBooking)
		{
			/** @var Entity\Booking\Booking|null $booking */
			$booking = $bookings->getByEntityId((int)$commandBooking->getId());
			if ($booking)
			{
				$booking
					->setCounter($commandBooking->getCounter())
					->setCounters($commandBooking->getCounters())
				;
				$orderedBookings->add($booking);
			}
		}

		return $orderedBookings;
	}
}
