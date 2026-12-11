<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Resource;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\Resource\UpdateResourceException;
use Bitrix\Booking\Internals\Integration\Crm\DealCategoryValidator;
use Bitrix\Booking\Internals\Repository\FavoritesRepositoryInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalServiceInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\ResourceAvatarService;
use Bitrix\Booking\Internals\Service\ResourceService;
use Bitrix\Booking\Internals\Service\ResourceSkuService;
use Bitrix\Booking\Internals\Service\ResourceSlotService;
use Bitrix\Booking\Service\BookingFeature;

class UpdateResourceCommandHandler
{
	private FavoritesRepositoryInterface $favoritesRepository;
	private ResourceService $resourceService;
	private ResourceAvatarService $resourceAvatarService;
	private JournalServiceInterface $journalService;
	private ResourceSkuService $resourceSkuService;
	private ResourceSlotService $resourceSlotService;
	private DealCategoryValidator $dealCategoryValidator;

	public function __construct()
	{
		$this->favoritesRepository = Container::getFavoritesRepository();
		$this->resourceService = Container::getResourceService();
		$this->resourceAvatarService = Container::getResourceAvatarService();
		$this->journalService = Container::getJournalService();
		$this->resourceSkuService = Container::getResourceSkuService();
		$this->resourceSlotService = Container::getResourceSlotService();
		$this->dealCategoryValidator = Container::getCrmDealCategoryValidator();
	}

	public function __invoke(UpdateResourceCommand $command): Entity\Resource\Resource
	{
		$this->checkFeatures();

		$currentResource = Container::getResourceRepository()->getById($command->resource->getId());

		if (!$currentResource || $currentResource->isDeleted())
		{
			throw new UpdateResourceException('Resource not found');
		}

		if (!$this->isValidType($command))
		{
			// a type removed while the wizard was open: the code tells the refusal apart from the
			// rest of the save failures (AC-062, ERR-003)
			throw (new UpdateResourceException('ResourceType not found'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NOT_FOUND)
			;
		}

		$dealCategoryResult = $this->dealCategoryValidator->validate(
			$command->resource->getDealCategoryId(),
			$currentResource->getDealCategoryId(),
			$command->updatedBy,
		);
		if (!$dealCategoryResult->isSuccess())
		{
			throw new UpdateResourceException($dealCategoryResult->getErrors()[0]->getMessage());
		}

		// unavailability is managed by its own commands; a copy read here would undo a close committed before the save
		$command->resource->unsetUnavailability();

		$this->resourceService->checkResourceEntitiesAccess(
			$command->resource->getEntityCollection(),
			$command->updatedBy,
			$currentResource->getEntityCollection(),
		);

		return Container::getTransactionHandler()->handle(
			fn: function() use ($command, $currentResource) {
				//update resource avatar
				$currentAvatarId = $currentResource->getAvatar()?->getId();
				$this->resourceAvatarService->handleAvatarUpdate($command->resource, $currentAvatarId);

				// update slot ranges
				$this->handleSlotRanges($command, $currentResource);
				$resourceEntityChanges = $this->resourceService->handleResourceEntities(
					$currentResource,
					$command->resource->getEntityCollection(),
				);
				$this->resourceSkuService->handleSkuRelations(
					$currentResource,
					$command->resource->getSkuCollection(),
				);

				// update resource
				$updatedResourceId = Container::getResourceRepository()->save($command->resource);
				$updatedResource = Container::getResourceRepository()->getById($updatedResourceId);
				if (!$updatedResource)
				{
					throw new UpdateResourceException();
				}

				// push resource to the favorites
				if (!$currentResource->isMain() && $updatedResource->isMain())
				{
					$this->favoritesRepository->pushPrimary([$updatedResource->getId()]);
				}

				// fire new ResourceUpdated event
				$this->journalService->append(
					new JournalEvent(
						entityId: $command->resource->getId(),
						type: JournalType::ResourceUpdated,
						data: array_merge(
							$command->toArray(),
							[
								'resource' => $updatedResource->toArray(),
								'currentUserId' => $command->updatedBy,
								'resourceEntityChanges' => $resourceEntityChanges,
							],
						),
					),
				);

				return $updatedResource;
			},
			errType: UpdateResourceException::class,
		);
	}

	private function isValidType(UpdateResourceCommand $command): bool
	{
		$resourceTypeId = $command->resource->getType()?->getId();

		if ($resourceTypeId)
		{
			return Container::getResourceTypeRepository()->isExists($resourceTypeId);
		}

		return true;
	}

	private function handleSlotRanges(UpdateResourceCommand $command, Entity\Resource\Resource $resource): void
	{
		$newRanges = $command->resource->getSlotRanges();
		$existedRanges = $resource->getSlotRanges();

		$this->resourceSlotService->fillFromCompanySchedule($newRanges);

		$consistencyResult = $this->resourceSlotService->check($newRanges);
		if (!$consistencyResult->isSuccess())
		{
			throw new UpdateResourceException($consistencyResult->getErrors()[0]->getMessage());
		}

		/** @var Entity\Slot\Range $range */
		foreach ($newRanges as $range)
		{
			$range->setResourceId($resource->getId());
			$range->setTypeId($resource->getType()->getId());
		}

		if ($newRanges->isEqual($existedRanges))
		{
			return;
		}

		if (!$existedRanges->isEmpty())
		{
			$rangesToRemove = $existedRanges->diff($newRanges);
			Container::getResourceSlotRepository()->remove($rangesToRemove);
		}

		if (!$newRanges->isEmpty())
		{
			$rangesToAdd = $newRanges->diff($existedRanges);
			Container::getResourceSlotRepository()->save($rangesToAdd);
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
