<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceType;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\ResourceType\UpdateResourceTypeException;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\ResourceType\ResourceTypeNameService;
use Bitrix\Booking\Provider\ResourceTypeProvider;

class UpdateResourceTypeCommandHandler
{
	public function __invoke(UpdateResourceTypeCommand $command): Entity\ResourceType\ResourceType
	{
		$lock = Container::getResourceTypeLock();
		$lock->acquire();

		try
		{
			return Container::getTransactionHandler()->handle(
				fn: $this->getUpdateTypeFunction($command),
				errType: UpdateResourceTypeException::class,
			);
		}
		finally
		{
			// the named lock belongs to the connection, so a rollback alone would not release it
			$lock->release();
		}
	}

	private function getUpdateTypeFunction(UpdateResourceTypeCommand $command): callable
	{
		return function() use ($command)
		{
			$id = (int)$command->resourceType->getId();
			$storedResourceType = Container::getResourceTypeRepository()->getById($id);

			if (!$storedResourceType)
			{
				throw (new UpdateResourceTypeException('Resource type has not been found'))
					->setCode(Exception::CODE_RESOURCE_TYPE_NOT_FOUND)
				;
			}

			$name = $this->prepareName($command->resourceType->getName());
			$command->resourceType->setName($name);

			// portals created before the check may hold duplicates: an untouched name stays as it is
			if ($name !== (string)$storedResourceType->getName())
			{
				$conflictingId = Container::getResourceTypeNameService()->findConflictingId($name, exceptId: $id);

				if ($conflictingId !== null)
				{
					throw (new UpdateResourceTypeException('Resource type name is already taken'))
						->setCode(Exception::CODE_RESOURCE_TYPE_NAME_TAKEN)
					;
				}
			}

			$resourceTypeId = Container::getResourceTypeRepository()->save($command->resourceType);
			$resourceType = Container::getResourceTypeRepository()->getById($resourceTypeId);
			if (!$resourceType)
			{
				throw new UpdateResourceTypeException();
			}

			// the push repeats the event data as it is, so a zeroed counter would blank the number
			// of resources for everyone else
			(new ResourceTypeProvider())->withResourceCnt($resourceType);

			Container::getJournalService()->append(
				new JournalEvent(
					entityId: $resourceType->getId(),
					type: JournalType::ResourceTypeUpdated,
					data: array_merge(
						$command->toArray(),
						['resourceType' => $resourceType->toArray()],
					),
				),
			);

			return $resourceType;
		};
	}

	private function prepareName(string|null $name): string
	{
		$name = trim((string)$name);

		if ($name === '')
		{
			throw (new UpdateResourceTypeException('Resource type name is empty'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NAME_EMPTY)
			;
		}

		if (mb_strlen($name) > ResourceTypeNameService::MAX_NAME_LENGTH)
		{
			throw (new UpdateResourceTypeException('Resource type name is too long'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NAME_TOO_LONG)
			;
		}

		return $name;
	}
}
