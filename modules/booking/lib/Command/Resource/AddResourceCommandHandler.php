<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\Resource;

use Bitrix\Booking\Access\Model\Resource as ResourceAccessModel;
use Bitrix\Booking\Access\ResourceAccessController;
use Bitrix\Booking\Access\ResourceAction;
use Bitrix\Booking\Command\Booking\AddBookingCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\Resource\CreateResourceException;
use Bitrix\Booking\Internals\Integration\Crm\DealCategoryValidator;
use Bitrix\Booking\Internals\Repository\ResourceRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceSlotRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceTypeRepositoryInterface;
use Bitrix\Booking\Internals\Repository\TransactionHandlerInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalServiceInterface;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\ResourceAvatarService;
use Bitrix\Booking\Internals\Service\ResourceService;
use Bitrix\Booking\Internals\Service\ResourceSkuService;
use Bitrix\Booking\Internals\Service\ResourceSlotService;
use Bitrix\Booking\Service\BookingFeature;
use Throwable;

class AddResourceCommandHandler
{
	private TransactionHandlerInterface $transactionHandler;
	private ResourceRepositoryInterface $resourceRepository;
	private ResourceService $resourceService;
	private ResourceAvatarService $resourceAvatarService;
	private JournalServiceInterface $journalService;
	private ResourceTypeRepositoryInterface $resourceTypeRepository;
	private ResourceSlotRepositoryInterface $resourceSlotRepository;
	private ResourceSkuService $resourceSkuService;
	private ResourceSlotService $resourceSlotService;
	private DealCategoryValidator $dealCategoryValidator;

	public function __construct()
	{
		$this->transactionHandler = Container::getTransactionHandler();
		$this->resourceRepository = Container::getResourceRepository();
		$this->resourceService = Container::getResourceService();
		$this->resourceAvatarService = Container::getResourceAvatarService();
		$this->journalService = Container::getJournalService();
		$this->resourceTypeRepository = Container::getResourceTypeRepository();
		$this->resourceSlotRepository = Container::getResourceSlotRepository();
		$this->resourceSkuService = Container::getResourceSkuService();
		$this->resourceSlotService = Container::getResourceSlotService();
		$this->dealCategoryValidator = Container::getCrmDealCategoryValidator();
	}

	public function __invoke(AddResourceCommand $command): Entity\Resource\Resource
	{
		$this->checkFeatures();

		if (!$this->isValidType($command))
		{
			// a type removed while the wizard was open: the code tells the refusal apart from the
			// rest of the save failures (AC-062, ERR-003)
			throw (new CreateResourceException('ResourceType not found'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NOT_FOUND)
			;
		}

		// a new resource has no funnel saved yet, so any funnel it names is a change and gets checked
		$dealCategoryResult = $this->dealCategoryValidator->validate(
			$command->resource->getDealCategoryId(),
			null,
			$command->createdBy,
		);
		if (!$dealCategoryResult->isSuccess())
		{
			throw new CreateResourceException($dealCategoryResult->getErrors()[0]->getMessage());
		}

		$this->resourceService->checkResourceEntitiesAccess(
			$command->resource->getEntityCollection(),
			$command->createdBy,
		);

		$storedAvatarId = $this->storeAvatar($command);

		try
		{
			return $this->transactionHandler->handle(
				fn: function() use ($command) {
					// save resource
					$command->resource->setCreatedBy($command->createdBy);
					$resourceId = $this->resourceRepository->save($command->resource);
					$resource = $this->resourceRepository->getById($resourceId);

					if (!$resource)
					{
						throw new CreateResourceException();
					}

					$this->resourceService->handleResourceEntities(
						$resource,
						$command->resource->getEntityCollection(),
					);
					$this->resourceSkuService->handleSkuRelations(
						$resource,
						$command->resource->getSkuCollection(),
					);

					// save slot ranges if any provided
					$this->handleSlotRanges($command, $resource);

					// fire new ResourceCreated event
					$this->journalService->append(
						new JournalEvent(
							entityId: $resource->getId(),
							type: JournalType::ResourceAdded,
							data: array_merge(
								$command->toArray(),
								[
									'resource' => $resource->toArray(),
									'currentUserId' => $command->createdBy,
								],
							),
						),
					);

					return $resource;
				},
				errType: CreateResourceException::class,
			);
		}
		catch (Throwable $error)
		{
			$this->resourceAvatarService->deleteAvatar($storedAvatarId);

			throw $error;
		}
	}

	private function storeAvatar(AddResourceCommand $command): int|null
	{
		$avatarIdBefore = $command->resource->getAvatar()?->getId();

		$this->resourceAvatarService->handleAvatarCreate($command->resource);
		$this->handleSourceAvatar($command);

		$avatarIdAfter = $command->resource->getAvatar()?->getId();

		return $avatarIdAfter === $avatarIdBefore ? null : $avatarIdAfter;
	}

	private function handleSourceAvatar(AddResourceCommand $command): void
	{
		$avatar = $command->resource->getAvatar();

		if (!$command->sourceResourceId || $avatar?->getId() || $avatar?->getEncodedFile())
		{
			return;
		}

		try
		{
			$sourceResource = $this->resourceRepository->getById($command->sourceResourceId);
			if (!$sourceResource)
			{
				return;
			}

			$canReadSource = ResourceAccessController::getInstance($command->createdBy)->check(
				ResourceAction::Read,
				ResourceAccessModel::createFromDomainObject($sourceResource),
			);
			if (!$canReadSource)
			{
				return;
			}

			$this->resourceAvatarService->handleAvatarCopy($command->resource, $sourceResource);
		}
		catch (Throwable $error)
		{
			$this->resourceAvatarService->logFailedCopy(
				'Booking: the avatar of the source resource could not be derived: ' . $error->getMessage(),
				$command->sourceResourceId,
			);
		}
	}

	private function isValidType(AddResourceCommand $command): bool
	{
		$typeId = $command->resource->getType()?->getId();

		if (!$typeId)
		{
			return false;
		}

		return $this->resourceTypeRepository->isExists($typeId);
	}

	private function handleSlotRanges(AddResourceCommand $command, Entity\Resource\Resource $resource): void
	{
		$slotRanges = $command->resource->getSlotRanges();

		$this->resourceSlotService->fillFromCompanySchedule($slotRanges);

		$consistencyResult = $this->resourceSlotService->check($slotRanges);
		if (!$consistencyResult->isSuccess())
		{
			throw new CreateResourceException($consistencyResult->getErrors()[0]->getMessage());
		}

		if ($slotRanges->isEmpty())
		{
			return;
		}

		/** @var Entity\Slot\Range $range */
		foreach ($slotRanges as $range)
		{
			$range->setResourceId($resource->getId());
			$range->setTypeId($resource->getType()->getId());
		}

		$this->resourceSlotRepository->save($slotRanges);
		$resource->setSlotRanges($slotRanges);
	}

	private function checkFeatures(): void
	{
		if (!BookingFeature::isFeatureEnabled(BookingFeature::FEATURE_ID_BOOKING))
		{
			throw new Exception('Feature is not available');
		}
	}
}
