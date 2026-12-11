<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceType;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\ResourceType\RemoveResourceTypeException;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Provider\ResourceTypeProvider;

class RemoveResourceTypeCommandHandler
{
	/**
	 * @return array{movedToTypeId: int|null, movedToType: array|null, resourceIds: int[]} what the
	 *         removal did with the resources of the type: the caller redraws itself from it without
	 *         a request of its own.
	 */
	public function __invoke(RemoveResourceTypeCommand $command): array
	{
		$lock = Container::getResourceTypeLock();
		$lock->acquire();

		try
		{
			return Container::getTransactionHandler()->handle(
				fn: $this->getRemoveTypeFunction($command),
				errType: RemoveResourceTypeException::class,
			);
		}
		finally
		{
			// the named lock belongs to the connection, so a rollback alone would not release it
			$lock->release();
		}
	}

	private function getRemoveTypeFunction(RemoveResourceTypeCommand $command): callable
	{
		return function() use ($command): array
		{
			$resourceType = Container::getResourceTypeRepository()->getById($command->id);

			// the removal works with the types of booking alone, the same rule the target of the
			// transfer and the renaming already follow: a type of another module is no type here
			if (
				!$resourceType
				|| $resourceType->getModuleId() !== Entity\ResourceType\ResourceType::INTERNAL_MODULE_ID
			)
			{
				throw (new RemoveResourceTypeException('Resource type has not been found'))
					->setCode(Exception::CODE_RESOURCE_TYPE_NOT_FOUND)
				;
			}

			$targetTypeId = $command->moveResourcesToTypeId;

			if ($targetTypeId !== null)
			{
				$this->checkTargetType($command->id, $targetTypeId);
			}

			// the check lives inside the transaction, so a resource created while the dialog was
			// open still stops the removal (AC-021)
			$activeResourcesCnt = $this->countActiveResources($command->id);

			if ($targetTypeId === null && $activeResourcesCnt > 0)
			{
				throw $this->createHasResourcesException($resourceType, $activeResourcesCnt);
			}

			$movedResourceIds = [];
			$targetType = null;

			if ($targetTypeId !== null)
			{
				// takes the hidden resources along with the working ones: the type moves whole
				$movedResourceIds = Container::getResourceRepository()->changeType($command->id, $targetTypeId);
				$targetType = $this->readTypeWithFreshResourcesCount($targetTypeId);
			}

			Container::getResourceTypeRepository()->remove($command->id);

			$journalService = Container::getJournalService();

			$journalService->append(
				new JournalEvent(
					entityId: $command->id,
					type: JournalType::ResourceTypeDeleted,
					data: [
						'id' => $command->id,
						'removedBy' => $command->removedBy,
						'movedToTypeId' => $targetTypeId,
						'movedToType' => $targetType?->toArray(),
						'resourceIds' => $movedResourceIds,
					],
				),
			);

			if ($movedResourceIds !== [])
			{
				// one row for the whole transfer: the event per resource is the background job's
				// business, so the answer does not wait for hundreds of them
				$journalService->append(
					new JournalEvent(
						entityId: $targetTypeId,
						type: JournalType::ResourceTypeResourcesMoved,
						data: [
							'typeId' => $command->id,
							'newTypeId' => $targetTypeId,
							'resourceIds' => $movedResourceIds,
							'movedBy' => $command->removedBy,
						],
					),
				);
			}

			return [
				'movedToTypeId' => $targetTypeId,
				'movedToType' => $targetType?->toArray(),
				'resourceIds' => $movedResourceIds,
			];
		};
	}

	/**
	 * The counter is read after the transfer: the "Types" section and the resource selector both
	 * hide a type with no working resources, so a stale zero would keep the target invisible
	 * (AC-079).
	 */
	private function readTypeWithFreshResourcesCount(int $typeId): Entity\ResourceType\ResourceType|null
	{
		$resourceType = Container::getResourceTypeRepository()->getById($typeId);

		if (!$resourceType)
		{
			return null;
		}

		(new ResourceTypeProvider())->withResourceCnt($resourceType);

		return $resourceType;
	}

	private function checkTargetType(int $id, int $targetTypeId): void
	{
		if ($targetTypeId === $id)
		{
			throw (new RemoveResourceTypeException('Resources can not be moved to the type being removed'))
				->setCode(Exception::CODE_INVALID_ARGUMENT)
			;
		}

		// the transfer offers the types of the module alone: a target of someone else's module
		// would take the resources of booking out of it with itself, so it is no target at all
		$targetExists = Container::getResourceTypeRepository()->isExists(
			$targetTypeId,
			Entity\ResourceType\ResourceType::INTERNAL_MODULE_ID,
		);

		if (!$targetExists)
		{
			// a code of its own: the dialog asks for another target under the transfer field, while
			// the code of the removed type would tell the user their own type is already gone
			// (ERR-004 against ERR-007)
			throw (new RemoveResourceTypeException('Target resource type has not been found'))
				->setCode(Exception::CODE_RESOURCE_TYPE_TARGET_NOT_FOUND)
			;
		}
	}

	/**
	 * Only a working resource blocks the removal: a type left with hidden ones goes away at once,
	 * and they keep a reference that reads as an empty type (AC-016, AC-022).
	 */
	private function countActiveResources(int $id): int
	{
		return Container::getResourceRepository()->getResourceTypeCount([$id])[$id] ?? 0;
	}

	/**
	 * The dialog redraws itself from the type that comes with the failure and makes no request of
	 * its own, so the counter goes out with it (ERR-005). Only what the dialog draws goes out: the
	 * notification settings of the type are none of its business.
	 */
	private function createHasResourcesException(
		Entity\ResourceType\ResourceType $resourceType,
		int $activeResourcesCnt,
	): RemoveResourceTypeException
	{
		$exception = (new RemoveResourceTypeException('The type can not be deleted. There are resources of type'))
			->setCode(Exception::CODE_RESOURCE_TYPE_HAS_RESOURCES)
			->setCustomData([
				'resourceType' => [
					'id' => $resourceType->getId(),
					'name' => $resourceType->getName(),
					'resourcesCnt' => $activeResourcesCnt,
				],
			])
		;

		$exception->setIsPublic(true);

		return $exception;
	}
}
