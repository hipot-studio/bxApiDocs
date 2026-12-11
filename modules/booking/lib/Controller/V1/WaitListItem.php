<?php

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Command\WaitListItem\AddWaitListItemCommand;
use Bitrix\Booking\Command\WaitListItem\CreateWaitListItemFromBookingCommand;
use Bitrix\Booking\Command\WaitListItem\UpdateWaitListItemCommand;
use Bitrix\Booking\Command\WaitListItem\RemoveWaitListItemCommand;
use Bitrix\Booking\Entity;
use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\ErrorBuilder;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Provider\WaitListItemProvider;
use Bitrix\Main\Engine\CurrentUser;

class WaitListItem extends BaseController
{
	public function addAction(CurrentUser $currentUser, array $waitListItem): Entity\WaitListItem\WaitListItem|null
	{
		try
		{
			/** @var Entity\WaitListItem\WaitListItem $waitListItemEntity */
			$waitListItemEntity = Entity\WaitListItem\WaitListItem::mapFromArray($waitListItem);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$userId = (int)$currentUser->getId();
		$addWaitListItemCommand = new AddWaitListItemCommand(
			createdBy: $userId,
			waitListItem: $waitListItemEntity,
		);

		$result = $this->runCommand($addWaitListItemCommand);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getWaitListItemForResponse((int)$result->getWaitListItem()->getId(), $userId);
	}

	public function updateAction(CurrentUser $currentUser, array $waitListItem): Entity\WaitListItem\WaitListItem|null
	{
		if (empty($waitListItem['id']))
		{
			$this->addError(ErrorBuilder::build('Wait list item identifier is not specified.'));

			return null;
		}

		$entity = Container::getWaitListItemRepository()->getById((int)$waitListItem['id'], (int)$currentUser->getId());
		if (!$entity)
		{
			$this->addError(ErrorBuilder::build('Wait list item has not been found.'));

			return null;
		}

		try
		{
			/** @var Entity\WaitListItem\WaitListItem $waitListItemEntity */
			$waitListItemEntity = Entity\WaitListItem\WaitListItem::mapFromArray([
				...$entity->toArray(),
				...$waitListItem,
			]);
		}
		catch (Exception $exception)
		{
			$this->addError(ErrorBuilder::buildFromException($exception));

			return null;
		}

		$userId = (int)$currentUser->getId();
		$command = new UpdateWaitListItemCommand(
			updatedBy: $userId,
			waitListItem: $waitListItemEntity,
		);

		$result = $this->runCommand($command);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getWaitListItemForResponse((int)$result->getWaitListItem()->getId(), $userId);
	}

	public function deleteAction(CurrentUser $currentUser, int $id): array|null
	{
		$command = new RemoveWaitListItemCommand(
			id: $id,
			removedBy: (int)$currentUser->getId(),
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $result->getData();
	}

	public function deleteListAction(CurrentUser $currentUser, array $ids): array
	{
		$filteredIds = array_values(array_filter($ids, 'is_int'));

		if (count($filteredIds) !== count($ids))
		{
			$this->addError(ErrorBuilder::build('ids should contain only integers'));

			return [];
		}

		foreach ($filteredIds as $id)
		{
			$command = new RemoveWaitListItemCommand(
				id: $id,
				removedBy: (int)$currentUser->getId(),
			);

			$commandResult = $command->run();
			if (!$commandResult->isSuccess())
			{
				$this->addErrors($commandResult->getErrors());
			}
		}

		return [];
	}

	public function createFromBookingAction(
		CurrentUser $currentUser,
		int $bookingId
	): Entity\WaitListItem\WaitListItem|null
	{
		$userId = (int)$currentUser->getId();
		$command = new CreateWaitListItemFromBookingCommand(
			bookingId: $bookingId,
			createdBy: $userId,
		);

		$result = $this->runCommand($command);
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return $this->getWaitListItemForResponse((int)$result->getWaitListItem()->getId(), $userId);
	}

	public function getAction(CurrentUser $currentUser, int $id): Entity\WaitListItem\WaitListItem|null
	{
		$waitListItem = null;

		try
		{
			$waitListItem = (new WaitListItemProvider())
				->getById(id: $id, userId: (int)$currentUser->getId())
			;
		}
		catch (Exception $e)
		{
			$this->addError(ErrorBuilder::buildFromException($e));

		}

		return $waitListItem;
	}

	/**
	 * The command hands back the item with crm data loaded without a rights check, so the response
	 * reads it anew with the rights of the user.
	 */
	private function getWaitListItemForResponse(int $id, int $userId): Entity\WaitListItem\WaitListItem|null
	{
		$waitListItem = (new WaitListItemProvider())->getById(
			id: $id,
			userId: $userId,
		);

		if (!$waitListItem)
		{
			$this->addError(ErrorBuilder::build('Wait list item has not been found.'));

			return null;
		}

		return $waitListItem;
	}
}
