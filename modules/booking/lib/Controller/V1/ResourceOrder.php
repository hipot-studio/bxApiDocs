<?php

declare(strict_types=1);

namespace Bitrix\Booking\Controller\V1;

use Bitrix\Booking\Command\ResourceOrder\MoveResourceOrderCommand;
use Bitrix\Booking\Command\ResourceOrder\SetResourceOrderCommand;
use Bitrix\Main\Engine\CurrentUser;

class ResourceOrder extends BaseController
{
	/** Well past any real favorites list of a manager: the tail of a longer request is junk and is cut off. */
	private const MAX_RESOURCES_IDS = 1000;

	public function setAction(array $resourcesIds): array|null
	{
		$preparedIds = $this->prepareResourcesIds($resourcesIds);
		if ($preparedIds === null)
		{
			return [];
		}

		$command = new SetResourceOrderCommand(
			managerId: (int)CurrentUser::get()->getId(),
			resourcesIds: $preparedIds,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * Moves one resource behind another, or to the front when there is no anchor.
	 *
	 * The whole list is not sent: by default a manager sees every main resource of the portal, so its
	 * size is set by the directory rather than by what the manager did.
	 */
	public function moveAction(int $resourceId, int|null $afterResourceId = null): array|null
	{
		if ($resourceId <= 0 || $resourceId === $afterResourceId)
		{
			return [];
		}

		$command = new MoveResourceOrderCommand(
			managerId: (int)CurrentUser::get()->getId(),
			resourceId: $resourceId,
			afterResourceId: $afterResourceId > 0 ? $afterResourceId : null,
		);

		$result = $command->run();
		if (!$result->isSuccess())
		{
			$this->addErrors($result->getErrors());

			return null;
		}

		return [];
	}

	/**
	 * Resource ids of the request, or null when it listed something but not one entry of it was an
	 * id at all.
	 *
	 * The empty array erases the personal order, so it has to mean the client asked for that. A
	 * request that carried only junk asks for nothing, and answering it with the erase would let a
	 * broken call drop a layout the manager never touched.
	 *
	 * @return int[]|null
	 */
	private function prepareResourcesIds(array $resourcesIds): array|null
	{
		$ids = [];

		foreach (array_slice($resourcesIds, 0, self::MAX_RESOURCES_IDS) as $resourceId)
		{
			if (is_numeric($resourceId) && (int)$resourceId > 0)
			{
				$ids[] = (int)$resourceId;
			}
		}

		return $ids === [] && $resourcesIds !== [] ? null : $ids;
	}
}
