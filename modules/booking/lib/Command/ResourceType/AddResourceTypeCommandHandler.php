<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceType;

use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\ResourceType\CreateResourceTypeException;
use Bitrix\Booking\Internals\Service\Journal\JournalEvent;
use Bitrix\Booking\Internals\Service\Journal\JournalType;
use Bitrix\Booking\Internals\Service\ResourceType\ResourceTypeNameService;

class AddResourceTypeCommandHandler
{
	public function __invoke(AddResourceTypeCommand $command): Entity\ResourceType\ResourceType
	{
		$lock = Container::getResourceTypeLock();
		$lock->acquire();

		try
		{
			return Container::getTransactionHandler()->handle(
				fn: $this->getNewTypeFunction($command),
				errType: CreateResourceTypeException::class,
			);
		}
		finally
		{
			// the named lock belongs to the connection, so a rollback alone would not release it
			$lock->release();
		}
	}

	private function getNewTypeFunction(AddResourceTypeCommand $command): callable
	{
		return function() use ($command)
		{
			$name = $this->prepareName($command->resourceType->getName());
			$command->resourceType->setName($name);

			if (Container::getResourceTypeNameService()->findConflictingId($name) !== null)
			{
				throw (new CreateResourceTypeException('Resource type name is already taken'))
					->setCode(Exception::CODE_RESOURCE_TYPE_NAME_TAKEN)
				;
			}

			$resourceTypeId = Container::getResourceTypeRepository()->save($command->resourceType);
			$resourceType = Container::getResourceTypeRepository()->getById($resourceTypeId);

			if (!$resourceType)
			{
				throw new CreateResourceTypeException();
			}

			Container::getJournalService()->append(
				new JournalEvent(
					entityId: $resourceType->getId(),
					type: JournalType::ResourceTypeAdded,
					data: array_merge(
						$command->toArray(),
						[
							'resourceType' => $resourceType->toArray(),
							'currentUserId' => $command->createdBy,
						],
					),
				),
			);

			return $resourceType;
		};
	}

	/**
	 * The same rules as renaming: REST sends the type as it is, without merging it with a stored
	 * record, so an unchecked name would let a nameless type through.
	 */
	private function prepareName(string|null $name): string
	{
		$name = trim((string)$name);

		if ($name === '')
		{
			throw (new CreateResourceTypeException('Resource type name is empty'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NAME_EMPTY)
			;
		}

		if (mb_strlen($name) > ResourceTypeNameService::MAX_NAME_LENGTH)
		{
			throw (new CreateResourceTypeException('Resource type name is too long'))
				->setCode(Exception::CODE_RESOURCE_TYPE_NAME_TOO_LONG)
			;
		}

		return $name;
	}
}
