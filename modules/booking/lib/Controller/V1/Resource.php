<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Command\Booking\RemoveBookingCommand;
use Bitrix\Booking\Command\Booking\UpdateBookingCommand;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\InvalidArgumentException;
use Bitrix\Booking\Internals\Exception\Resource\ResourceNotFoundException;
use Bitrix\Booking\Internals\Repository\ORM\ResourceRepository;
use Bitrix\Booking\Internals\Service\Logger\EventLogger;
use Bitrix\Booking\Internals\Service\Logger\LogLevelEnum;
use Bitrix\Booking\Internals\Service\Resource\ResourceUnavailabilityService;
use Bitrix\Booking\Command\Resource\AddResourceCommand;
use Bitrix\Booking\Command\Resource\RemoveResourceCommand;
use Bitrix\Booking\Command\Resource\SetResourceUnavailabilityCommand;
use Bitrix\Booking\Command\Resource\UpdateResourceCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Provider\Params\Booking\BookingFilter;
use Bitrix\Booking\Provider\Params\GridParams;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSort;
use Bitrix\Booking\Provider\ResourceProvider;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\UI\PageNavigation;
use DateTimeImmutable;

class Resource extends BaseController
{
	private int $userId;
	
	protected function init()
	{
		parent::init();

		$this->userId = (int)CurrentUser::get()->getId();
	}

	public function listAction(
		PageNavigation $navigation,
		array $filter = [],
		array $sort = [],
	): Entity\Resource\ResourceCollection
	{
		return (new ResourceProvider())->getList(
			gridParams: new GridParams(
				limit: $navigation->getLimit(),
				offset: $navigation->getOffset(),
				filter: new ResourceFilter($filter),
				sort: new ResourceSort($sort),
			),
			userId: $this->userId,
		);
	}

	public function getAction(
		ResourceRepository $repository,
		int $id,
	): Entity\Resource\Resource|null
	{
		try
		{
			$resource = $repository->getById($id, $this->userId);
			if (!$resource)
			{
				$this->addError(ErrorBuilder::build('Resource has not been found.'));

				return null;
			}

			$repository->withSkus(new Entity\Resource\ResourceCollection($resource));

			return $resource;
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

			return null;
		}
	}

	public function addAction(
		array $resource,
		int|null $copies = null,
		int|null $sourceResourceId = null,
	): Entity\Resource\Resource|null
	{
		if (is_array($resource['avatar'] ?? null))
		{
			unset($resource['avatar']['id']);
		}

		try
		{
			$resource = Entity\Resource\Resource::mapFromArray($resource);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$command = new AddResourceCommand(
			createdBy: $this->userId,
			resource: $resource,
			copies: $copies,
			sourceResourceId: $sourceResourceId,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getResource();
	}

	public function updateAction(array $resource): Entity\Resource\Resource|null
	{
		if (empty($resource['id']))
		{
			$this->addError(ErrorBuilder::build('Resource identifier is not specified.'));

			return null;
		}

		$entity = Container::getResourceRepository()->getById((int)$resource['id']);
		if (!$entity)
		{
			$this->addError(ErrorBuilder::build('Resource has not been found.'));

			return null;
		}

		if (is_array($resource['avatar'] ?? null))
		{
			$resource['avatar']['id'] = ($resource['avatar']['encodedFile'] ?? null)
				? null
				: $entity->getAvatar()?->getId();
		}

		try
		{
			$resource = Entity\Resource\Resource::mapFromArray([...$entity->toArray(), ...$resource]);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$command = new UpdateResourceCommand(
			updatedBy: $this->userId,
			resource: $resource,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getResource();
	}

	public function forceDeleteAction(int $id): array|null
	{
		$futureBookings = Container::getBookingRepository()->getList(
			filter: new BookingFilter([
				'RESOURCE_ID' => [$id],
				'WITHIN' => [
					'DATE_FROM' => time(),
				],
			]),
		);

		$removedBookingIds = [];
		foreach ($futureBookings as $booking)
		{
			/** @var Entity\Booking\Booking $booking */
			$removeBookingCommand = new RemoveBookingCommand(
				id: $booking->getId(),
				removedBy: $this->userId,
				scenario: Entity\Booking\BookingDeletionScenario::Manager,
			);

			$removeBookingResult = $removeBookingCommand->run();
			if (!$removeBookingResult->isSuccess())
			{
				$this->addErrors($removeBookingResult->getErrors());

				return null;
			}

			$removedBookingIds[] = $booking->getId();
		}

		$removeResourceCommand = new RemoveResourceCommand(
			id: $id,
			removedBy: $this->userId,
		);

		$removeResourceResult = $removeResourceCommand->run();
		if (!$removeResourceResult->isSuccess())
		{
			$this->addErrors($removeResourceResult->getErrors());

			return null;
		}

		return [
			'removedBookingIds' => $removedBookingIds,
		];
	}

	public function deleteAction(int $id): array|null
	{
		$command = new RemoveResourceCommand(
			id: $id,
			removedBy: $this->userId,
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
			$command = new RemoveResourceCommand(
				id: $id,
				removedBy: $this->userId,
			);

			$command->run();
		}

		return [];
	}

	public function hasFutureBookingsAction(int $resourceId): bool
	{
		return !Container::getBookingRepository()->getList(
			limit: 1,
			filter: new BookingFilter([
				'RESOURCE_ID' => [$resourceId],
				'WITHIN' => [
					'DATE_FROM' => time(),
				],
			]),
		)->isEmpty();
	}

	public function hasBookingsInPeriodAction(int $resourceId, int $untilTs, int|null $fromTs = null): bool|null
	{
		$now = time();

		$resource = $this->resolveRequestedResource($resourceId, $untilTs, $now);
		if ($resource === null)
		{
			return null;
		}

		$periodToExamine = Container::getResourceUnavailabilityService()
			->getPeriodToExamine($resource, $fromTs, $untilTs, $now)
		;
		if ($periodToExamine === null)
		{
			return false;
		}

		return !empty(
			Container::getBookingRepository()->getIdsOfResourceInPeriod(
				$resourceId,
				$periodToExamine->getDateFrom()->getTimestamp(),
				$periodToExamine->getDateTo()->getTimestamp(),
				limit: 1,
			)
		);
	}

	/**
	 * The window is worked out once here and carried by the client into every chunk and into the closing.
	 */
	public function countBookingsInPeriodAction(int $resourceId, int $untilTs, int|null $fromTs = null): array|null
	{
		$now = time();

		$resource = $this->resolveRequestedResource($resourceId, $untilTs, $now);
		if ($resource === null)
		{
			return null;
		}

		$periodToExamine = Container::getResourceUnavailabilityService()
			->getPeriodToExamine($resource, $fromTs, $untilTs, $now)
		;
		if ($periodToExamine === null)
		{
			return [
				'count' => 0,
				'fromTs' => $untilTs,
			];
		}

		return [
			'count' => Container::getBookingRepository()->getCountOfResourceInPeriod(
				$resourceId,
				$periodToExamine->getDateFrom()->getTimestamp(),
				$periodToExamine->getDateTo()->getTimestamp(),
			),
			'fromTs' => $periodToExamine->getDateFrom()->getTimestamp(),
		];
	}

	public function setUnavailabilityAction(
		int $resourceId,
		int $untilTs,
		int|null $fromTs = null,
	): Entity\Resource\Resource|null
	{
		return $this->runUnavailabilityCommand($resourceId, $fromTs, $untilTs);
	}

	public function clearUnavailabilityAction(int $resourceId): Entity\Resource\Resource|null
	{
		return $this->runUnavailabilityCommand($resourceId, null, null);
	}

	public function transferBookingsChunkAction(
		int $resourceId,
		int $targetResourceId,
		int $untilTs,
		int|null $afterBookingId = null,
		int|null $fromTs = null,
	): array|null
	{
		$now = time();

		if ($this->resolveRequestedResource($resourceId, $untilTs, $now) === null)
		{
			return null;
		}

		// refused before a single booking moves: a refusal halfway would split the period between resources
		$target = $this->resolveTransferTarget($resourceId, $targetResourceId);
		if ($target === null)
		{
			return null;
		}

		$chunk = $this->getChunk($resourceId, $untilTs, $afterBookingId, $fromTs, $now);

		$transferredBookingIds = [];
		$conflictedBookingIds = [];

		// a booking removed since the ids were read does not come back: neither transferred nor conflicted
		$bookings = Container::getBookingRepository()->getByIds($chunk['bookingIds']);
		if (!$bookings->isEmpty())
		{
			[
				'transferable' => $transferable,
				'conflicted' => $conflicted,
			] = Container::getResourceTransferClassifier()->classify(
				$target,
				$this->makeOccupancySearchPeriod($bookings),
				$bookings,
				$now,
			);

			$conflictedBookingIds = array_values($conflicted->getEntityIds());

			/** @var Entity\Booking\Booking $booking */
			foreach ($transferable as $booking)
			{
				// a transfer the command refuses leaves the booking on the source, so it counts as conflicted
				if ($this->transferBooking($booking, $resourceId, $target))
				{
					$transferredBookingIds[] = $booking->getId();
				}
				else
				{
					$conflictedBookingIds[] = $booking->getId();
				}
			}
		}

		return [
			'transferredBookingIds' => $transferredBookingIds,
			'conflictedBookingIds' => $conflictedBookingIds,
			'afterBookingId' => $chunk['cursor'],
			'fromTs' => $chunk['from'],
			'isDone' => $chunk['isDone'],
		];
	}

	public function forceSetUnavailabilityChunkAction(
		int $resourceId,
		int $untilTs,
		int|null $afterBookingId = null,
		int|null $fromTs = null,
	): array|null
	{
		$now = time();

		if ($this->resolveRequestedResource($resourceId, $untilTs, $now) === null)
		{
			return null;
		}

		$chunk = $this->getChunk($resourceId, $untilTs, $afterBookingId, $fromTs, $now);

		$removedBookingIds = [];
		foreach ($chunk['bookingIds'] as $bookingId)
		{
			$removeBookingCommand = new RemoveBookingCommand(
				id: $bookingId,
				removedBy: $this->userId,
				scenario: Entity\Booking\BookingDeletionScenario::Manager,
			);

			$removeBookingResult = $removeBookingCommand->run();
			if (!$removeBookingResult->isSuccess())
			{
				$this->addErrors($removeBookingResult->getErrors());

				// the ids already removed travel with the refusal; no cursor: the walk stopped halfway
				return [
					'removedBookingIds' => $removedBookingIds,
					'afterBookingId' => null,
					'fromTs' => $chunk['from'],
					'isDone' => false,
				];
			}

			$removedBookingIds[] = $bookingId;
		}

		return [
			'removedBookingIds' => $removedBookingIds,
			'afterBookingId' => $chunk['cursor'],
			'fromTs' => $chunk['from'],
			'isDone' => $chunk['isDone'],
		];
	}

	/**
	 * The cursor is the last identifier examined, not the last changed, or a booking left behind comes back.
	 *
	 * @return array{bookingIds: int[], cursor: int|null, isDone: bool, from: int}
	 */
	private function getChunk(
		int $resourceId,
		int $untilTs,
		int|null $afterBookingId,
		int|null $fromTs,
		int $now,
	): array
	{
		// raised to now: a window coming back from the client must not reach into the past
		$from = max((int)$fromTs, $now);

		if ($untilTs <= $from)
		{
			return [
				'bookingIds' => [],
				'cursor' => null,
				'isDone' => true,
				'from' => $from,
			];
		}

		$bookingIds = Container::getBookingRepository()->getIdsOfResourceInPeriod(
			resourceId: $resourceId,
			from: $from,
			to: $untilTs,
			limit: ResourceUnavailabilityService::CHUNK_SIZE + 1,
			afterId: $afterBookingId,
		);

		$isDone = count($bookingIds) <= ResourceUnavailabilityService::CHUNK_SIZE;
		$bookingIds = array_slice($bookingIds, 0, ResourceUnavailabilityService::CHUNK_SIZE);

		return [
			'bookingIds' => $bookingIds,
			'cursor' => $isDone ? null : $bookingIds[array_key_last($bookingIds)],
			'isDone' => $isDone,
			'from' => $from,
		];
	}

	/**
	 * An external target is refused: it has no data block, so its unavailability never reaches the classifier.
	 */
	private function resolveTransferTarget(int $resourceId, int $targetResourceId): Entity\Resource\Resource|null
	{
		if ($targetResourceId === $resourceId)
		{
			$this->addError(
				ErrorBuilder::buildFromException(
					new InvalidArgumentException('A booking cannot be transferred to the resource being closed'),
				),
			);

			return null;
		}

		$target = Container::getResourceRepository()->getById($targetResourceId);
		if (!$target || $target->isDeleted() || $target->isExternal())
		{
			$this->addError(ErrorBuilder::buildFromException(new ResourceNotFoundException()));

			return null;
		}

		return $target;
	}

	/**
	 * The spread of the chunk, not the whole period being closed, or the target is re-read in full every time.
	 * A repeating booking is left out: its period may lie a year back and the series is conflicted anyway.
	 */
	private function makeOccupancySearchPeriod(Entity\Booking\BookingCollection $bookings): Entity\DatePeriod|null
	{
		$from = null;
		$to = null;

		/** @var Entity\Booking\Booking $booking */
		foreach ($bookings as $booking)
		{
			$datePeriod = $booking->getDatePeriod();
			if ($datePeriod === null || $booking->isEventRecurring())
			{
				continue;
			}

			$bookingFrom = $datePeriod->getDateFrom()->getTimestamp();
			$bookingTo = $datePeriod->getDateTo()->getTimestamp();

			$from = $from === null ? $bookingFrom : min($from, $bookingFrom);
			$to = $to === null ? $bookingTo : max($to, $bookingTo);
		}

		if ($from === null || $to === null || $to <= $from)
		{
			return null;
		}

		return new Entity\DatePeriod(
			new DateTimeImmutable('@' . $from),
			new DateTimeImmutable('@' . $to),
		);
	}

	/**
	 * A full update on purpose: reminders, notifications of the target and the calendar event follow.
	 */
	private function transferBooking(
		Entity\Booking\Booking $booking,
		int $resourceId,
		Entity\Resource\Resource $target,
	): bool
	{
		$fields = $booking->toArray();
		$fields['resources'] = $this->replaceResource($fields['resources'], $resourceId, $target);

		try
		{
			$transferred = Entity\Booking\Booking::mapFromArray($fields);
		}
		catch (Exception $exception)
		{
			// the caller sees only a conflict, and a mapping failure is not one: the log tells them apart
			(new EventLogger())->log(LogLevelEnum::Error, $exception->getMessage());

			return false;
		}

		$command = new UpdateBookingCommand(
			updatedBy: $this->userId,
			booking: $transferred,
		);

		return $command->run()->isSuccess();
	}

	/**
	 * If the booking already holds the target, the closed resource just leaves: a duplicate would stay.
	 */
	private function replaceResource(array $resources, int $resourceId, Entity\Resource\Resource $target): array
	{
		$targetId = $target->getId();
		$holdsTarget = false;
		foreach ($resources as $resource)
		{
			$holdsTarget = $holdsTarget || (int)($resource['id'] ?? 0) === $targetId;
		}

		$result = [];
		foreach ($resources as $resource)
		{
			if ((int)($resource['id'] ?? 0) !== $resourceId)
			{
				$result[] = $resource;

				continue;
			}

			if (!$holdsTarget)
			{
				$result[] = [...$target->toArray(), 'isPrimary' => $resource['isPrimary'] ?? false];
			}
		}

		return $result;
	}

	private function runUnavailabilityCommand(
		int $resourceId,
		int|null $fromTs,
		int|null $untilTs,
	): Entity\Resource\Resource|null
	{
		$command = new SetResourceUnavailabilityCommand(
			resourceId: $resourceId,
			updatedBy: $this->userId,
			unavailableFrom: $fromTs,
			unavailableUntil: $untilTs,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getResource();
	}

	private function resolveRequestedResource(
		int $resourceId,
		int $untilTs,
		int $now,
	): Entity\Resource\Resource|null
	{
		try
		{
			Container::getResourceUnavailabilityService()->checkEndIsWithinBounds($untilTs, $now);
		}
		catch (InvalidArgumentException $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$resource = Container::getResourceRepository()->getById($resourceId);
		if (!$resource || $resource->isDeleted())
		{
			$this->addError(ErrorBuilder::buildFromException(new ResourceNotFoundException()));

			return null;
		}

		return $resource;
	}
}
