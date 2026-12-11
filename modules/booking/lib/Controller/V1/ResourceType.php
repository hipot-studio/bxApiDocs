<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Command\ResourceType\AddResourceTypeCommand;
use Bitrix\Booking\Command\ResourceType\RemoveResourceTypeCommand;
use Bitrix\Booking\Command\ResourceType\UpdateResourceTypeCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Provider\Params\GridParams;
use Bitrix\Booking\Provider\Params\ResourceType\ResourceTypeFilter;
use Bitrix\Booking\Provider\Params\ResourceType\ResourceTypeSort;
use Bitrix\Booking\Provider\ResourceTypeProvider;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Request;
use Bitrix\Main\UI\PageNavigation;

class ResourceType extends BaseController
{
	private ResourceTypeProvider $resourceTypeProvider;

	public function __construct(Request $request = null)
	{
		parent::__construct($request);

		$this->resourceTypeProvider = new ResourceTypeProvider();
	}

	public function listAction(
		PageNavigation $navigation,
		array $filter = [],
		array $sort = [],
	): Entity\ResourceType\ResourceTypeCollection
	{
		$navigation->allowAllRecords(true)->initFromUri();

		$resourceTypes = $this->resourceTypeProvider->getList(
			new GridParams(
				limit: $navigation->getLimit(),
				offset: $navigation->getOffset(),
				filter: new ResourceTypeFilter($filter),
				sort: new ResourceTypeSort($sort),
			),
			userId: (int)CurrentUser::get()->getId(),
		);

		$this->resourceTypeProvider->withResourcesCnt($resourceTypes);

		return $resourceTypes;
	}

	public function getAction(int $id): Entity\ResourceType\ResourceType|null
	{
		try
		{
			$resourceType = $this->resourceTypeProvider->getById(
				userId: (int)CurrentUser::get()->getId(),
				id: $id
			);

			$this->resourceTypeProvider->withResourceCnt($resourceType);

			return $resourceType;
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

			return null;
		}
	}

	public function addAction(array $resourceType): Entity\ResourceType\ResourceType|null
	{
		try
		{
			$resourceType = Entity\ResourceType\ResourceType::mapFromArray($resourceType);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		// the module the type belongs to is not asked of the request: the lists of the interface
		// and the check of the name know the types of booking alone
		$resourceType->setModuleId(Entity\ResourceType\ResourceType::INTERNAL_MODULE_ID);

		$command = new AddResourceTypeCommand(
			createdBy: (int) CurrentUser::get()->getId(),
			resourceType: $resourceType,
			rangeCollection: null,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getResourceType();
	}

	public function updateAction(array $resourceType): Entity\ResourceType\ResourceType|null
	{
		if (empty($resourceType['id']))
		{
			$this->addError(ErrorBuilder::build('Resource type identifier is not specified.'));

			return null;
		}

		$entity = $this->getInternalTypeById((int)$resourceType['id']);
		if (!$entity)
		{
			$this->addError(
				ErrorBuilder::build(
					'Resource type has not been found.',
					Exception::CODE_RESOURCE_TYPE_NOT_FOUND,
				),
			);

			return null;
		}

		try
		{
			$resourceType = Entity\ResourceType\ResourceType::mapFromArray([
				...$entity->toArray(),
				...$resourceType,
				// the type stays in the module it was created in: a `moduleId` of the request
				// would take it out of every list of booking while the resources of the portal
				// keep pointing at it
				'moduleId' => $entity->getModuleId(),
			]);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$command = new UpdateResourceTypeCommand(
			updatedBy: (int) CurrentUser::get()->getId(),
			resourceType: $resourceType,
			rangeCollection: null,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		/** @var Entity\ResourceType\ResourceType $resourceType */
		$resourceType = $result->getResourceType();

		$this->resourceTypeProvider->withResourceCnt($resourceType);

		return $resourceType;
	}

	/**
	 * @return array{movedToTypeId: int|null, movedToType: array|null, resourceIds: int[]}|null the
	 *         transfer the removal performed: the interface redraws the target type and the moved
	 *         resources from it without a second request.
	 */
	public function deleteAction(int $id, int|null $newTypeId = null): array|null
	{
		$command = new RemoveResourceTypeCommand(
			id: $id,
			removedBy: (int) CurrentUser::get()->getId(),
			moveResourcesToTypeId: $newTypeId,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	/**
	 * The interface works with the types of booking, so a type of another module is no type at all
	 * here: it is not the one being renamed and not the one the resources move to.
	 */
	private function getInternalTypeById(int $id): Entity\ResourceType\ResourceType|null
	{
		$resourceType = $this->resourceTypeProvider->getById(
			userId: (int)CurrentUser::get()->getId(),
			id: $id,
		);

		if (
			!$resourceType
			|| $resourceType->getModuleId() !== Entity\ResourceType\ResourceType::INTERNAL_MODULE_ID
		)
		{
			return null;
		}

		return $resourceType;
	}
}
