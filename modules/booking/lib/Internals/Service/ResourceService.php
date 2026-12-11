<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\Resource\ExternalResourceException;
use Bitrix\Booking\Internals\Exception\Resource\ResourceCalendarAccessDeniedException;
use Bitrix\Booking\Internals\Integration\Calendar\CalendarAccess;
use Bitrix\Booking\Internals\Integration\Crm\DealCategoryValidator;
use Bitrix\Booking\Internals\Model\Enum\ResourceLinkedEntityType;
use Bitrix\Booking\Internals\Model\ResourceLinkedEntityData\CalendarData;
use Bitrix\Booking\Internals\Repository\ORM\BookingResourceRepository;
use Bitrix\Booking\Internals\Repository\ORM\ResourceLinkedEntityRepository;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceTypeRepositoryInterface;
use Bitrix\Booking\Internals\Service\DelayedTask\Data\ResourceLinkedEntitiesChangedData;
use Bitrix\Booking\Internals\Service\DelayedTask\Data\ResourceLinkedEntityDiff\ResourceLinkedEntityCollectionDiff;
use Bitrix\Booking\Provider\Params\Resource\ResourceFilter;
use Bitrix\Booking\Provider\Params\Resource\ResourceSelect;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class ResourceService
{
	public function __construct(
		private readonly BookingResourceRepository $bookingResourceRepository,
		private readonly ResourceRepositoryInterface $resourceRepository,
		private readonly ResourceTypeRepositoryInterface $resourceTypeRepository,
		private readonly ResourceLinkedEntityRepository $resourceLinkedEntityRepository,
		private readonly CalendarAccess $calendarAccess,
		private readonly DealCategoryValidator $dealCategoryValidator,
	)
	{
	}

	public function handleResourceRelations(
		Entity\Booking\Booking $booking,
		Entity\Resource\ResourceCollection $resourceCollection
	): void
	{
		$this->bookingResourceRepository->link($booking, $resourceCollection);
		$booking->setResourceCollection($resourceCollection);
	}

	/**
	 * Rooms are verified here and not while linking: TransactionHandler repacks anything thrown
	 * inside the transaction, so the error code would never reach the client.
	 *
	 * @throws ResourceCalendarAccessDeniedException
	 */
	public function checkResourceEntitiesAccess(
		Entity\Resource\ResourceLinkedEntityCollection $newEntities,
		int $userId,
		Entity\Resource\ResourceLinkedEntityCollection|null $linkedEntities = null,
	): void
	{
		foreach ($newEntities as $entity)
		{
			$data = $entity->getData();
			if ($entity->getEntityType() !== ResourceLinkedEntityType::Calendar || !$data instanceof CalendarData)
			{
				continue;
			}

			// Both answers are remembered for the hit: a room repeated across entities is asked about
			// once, and keepLinkableCalendar reads the filtered list back inside the transaction.
			// An entity left without employees is dropped there anyway, so its room is not asked about.
			$locationId = $data->getLocationId();
			if (
				!$locationId
				|| $locationId === $this->getLinkedLocationId($entity, $linkedEntities)
				|| $this->calendarAccess->filterEmployees($data->getUserIds()) === []
				|| $this->calendarAccess->canBookRoom($locationId, $userId)
			)
			{
				continue;
			}

			throw new ResourceCalendarAccessDeniedException(
				(string)Loc::getMessage('BOOKING_RESOURCE_SERVICE_CALENDAR_ROOM_ACCESS_DENIED'),
				$locationId,
			);
		}
	}

	public function handleResourceEntities(
		Entity\Resource\Resource $resource,
		Entity\Resource\ResourceLinkedEntityCollection $newEntities,
	): ResourceLinkedEntitiesChangedData|null
	{
		$currentEntities = $resource->getEntityCollection();

		if ($newEntities->isEqual($currentEntities))
		{
			return null;
		}

		$this->resourceLinkedEntityRepository->unLink($resource, $currentEntities);
		$filteredEntitiesToLink = $this->filterResourceEntitiesToLink($newEntities);
		$this->resourceLinkedEntityRepository->link($resource, $filteredEntitiesToLink);
		$resource->setEntityCollection($filteredEntitiesToLink);

		return new ResourceLinkedEntitiesChangedData(
			resourceId: $resource->getId(),
			diffResult: ResourceLinkedEntityCollectionDiff::fromCollections($currentEntities, $filteredEntitiesToLink),
		);
	}

	/**
	 * An external resource the collection names for the first time is created here, on behalf of $userId.
	 */
	public function loadResourceCollection(
		Entity\Resource\ResourceCollection $resourceCollection,
		int $userId,
	): Entity\Resource\ResourceCollection
	{
		$resourceIds = $this->getExternalResourceIds($resourceCollection, $userId) ?? [];
		/** @var Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			$resourceIds[] = $resource->getId();
		}

		if (empty($resourceIds))
		{
			throw new Exception('Empty resource collection');
		}

		$primaryResourceId = $resourceCollection->getPrimary()?->getId();

		$resources = $this->resourceRepository->getList(
			filter: new ResourceFilter([
				'ID' => $resourceIds,
				'INCLUDE_DELETED' => true,
			]),
			select: (new ResourceSelect())->prepareSelect(),
		);

		$primaryResource = null;
		foreach ($resources as $resource)
		{
			if ($primaryResourceId === $resource->getId())
			{
				$primaryResource = $resource;

				break;
			}
		}

		if ($primaryResourceId && $primaryResource)
		{
			$resources->setPrimary($primaryResource);
		}

		return $resources;
	}

	private function getExternalResourceIds(Entity\Resource\ResourceCollection $resourceCollection, int $userId): array
	{
		if ($resourceCollection->isEmpty())
		{
			return [];
		}

		$externalResourceIds = [];
		$externalResourcesByType = [];
		$externalTypes = [];
		$externalTypesDbCache = [];

		/** @var Entity\Resource\Resource $resource */
		foreach ($resourceCollection as $resource)
		{
			if (!$resource->isExternal())
			{
				continue;
			}

			if (!$resource->getType()?->getModuleId())
			{
				throw new ExternalResourceException('ModuleId of resource type is not specified');
			}

			if (!$resource->getType()?->getCode())
			{
				throw new ExternalResourceException('Code of resource type is not specified');
			}

			$externalType = $this->getResourceExternalType(
				$externalTypesDbCache,
				$resource->getType(),
			);

			$externalResourcesByType[$externalType->getId()][$resource->getExternalId()] = $resource;
			$externalTypes[$externalType->getId()] = $externalType;
		}

		foreach ($externalResourcesByType as $externalTypeId => $typedExternalResources)
		{
			$externalResources = $this->resourceRepository->getList(
				filter: (new ResourceFilter([
					'TYPE_ID' => $externalTypeId,
					'EXTERNAL_ID' => array_keys($typedExternalResources),
				])),
				select: (new ResourceSelect())->prepareSelect(),
			);

			foreach ($typedExternalResources as $externalId => $externalResource)
			{
				$foundResource = null;
				foreach ($externalResources as $dbResource)
				{
					if ($dbResource->getExternalId() === $externalId)
					{
						$foundResource = $dbResource;
						break;
					}
				}

				if ($foundResource === null)
				{
					$this->checkDealCategoryOfNewResource($externalResource, $userId);

					$externalResource->setType($externalTypes[$externalTypeId]);
					$savedResourceId = $this->resourceRepository->save($externalResource);
					$externalResourceIds[] = $savedResourceId;
				}
				else
				{
					$externalResourceIds[] = $foundResource->getId();
				}
			}
		}

		return $externalResourceIds;
	}

	/**
	 * A resource created along with a booking is still a new resource, so the funnel it names passes the same
	 * check the resource commands apply: otherwise any booking action would save a funnel the user may not use.
	 */
	private function checkDealCategoryOfNewResource(Entity\Resource\Resource $resource, int $userId): void
	{
		$result = $this->dealCategoryValidator->validate($resource->getDealCategoryId(), null, $userId);
		if (!$result->isSuccess())
		{
			throw new ExternalResourceException($result->getErrors()[0]->getMessage());
		}
	}

	private function getResourceExternalType(
		array &$externalTypesDbCache,
		Entity\ResourceType\ResourceType $resourceType,
	): Entity\ResourceType\ResourceType
	{
		$resourceTypeModuleId = $resourceType->getModuleId();
		$resourceTypeCode = $resourceType->getCode();
		$cacheKey = sprintf('%s|%s', $resourceTypeModuleId, $resourceTypeCode);

		$externalType = $externalTypesDbCache[$cacheKey] ?? null;
		if ($externalType)
		{
			return $externalType;
		}

		$externalType = $this->resourceTypeRepository->getByModuleIdAndCode(
			$resourceTypeModuleId,
			$resourceTypeCode
		);
		$externalTypesDbCache[$cacheKey] = $externalType;

		if ($externalType)
		{
			return $externalType;
		}

		$externalTypeId = $this->resourceTypeRepository->save($resourceType);
		$externalType = $this->resourceTypeRepository->getById($externalTypeId);
		$externalTypesDbCache[$cacheKey] = $externalType;

		return $externalType;
	}

	private function filterResourceEntitiesToLink(
		Entity\Resource\ResourceLinkedEntityCollection $entityCollection,
	): Entity\Resource\ResourceLinkedEntityCollection
	{
		$entitiesToLink = new Entity\Resource\ResourceLinkedEntityCollection();
		foreach ($entityCollection as $entity)
		{
			switch ($entity->getEntityType())
			{
				case ResourceLinkedEntityType::Calendar:
					if (!$entity->getData() || !$this->keepLinkableCalendar($entity))
					{
						continue 2;
					}
					break;
				default:
					// For other types, we don't have any additional checks
					break;
			}

			$entitiesToLink->add($entity);
		}

		return $entitiesToLink;
	}

	/**
	 * Users are not checked for access, only sanitized: an unknown, inactive or external user is
	 * incorrect data, not a denial. A calendar left without employees is not linked at all.
	 */
	private function keepLinkableCalendar(Entity\Resource\ResourceLinkedEntity $entity): bool
	{
		$data = $entity->getData();
		if (!$data instanceof CalendarData)
		{
			return true;
		}

		$data->setUserIds($this->calendarAccess->filterEmployees($data->getUserIds()));

		return $data->getUserIds() !== [];
	}

	private function getLinkedLocationId(
		Entity\Resource\ResourceLinkedEntity $entity,
		Entity\Resource\ResourceLinkedEntityCollection|null $linkedEntities,
	): int|null
	{
		$linked = $linkedEntities
			?->getByTypeAndId($entity->getEntityType(), $entity->getEntityId())
			->getFirstCollectionItem()
			?->getData()
		;

		return $linked instanceof CalendarData ? $linked->getLocationId() : null;
	}
}
