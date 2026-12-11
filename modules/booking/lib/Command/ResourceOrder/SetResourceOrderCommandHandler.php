<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceOrder;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\ResourceOrder\SetResourceOrderException;
use Bitrix\Booking\Internals\Repository\FavoritesRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceOrderRepositoryInterface;

class SetResourceOrderCommandHandler
{
	private FavoritesRepositoryInterface $favoritesRepository;
	private ResourceOrderRepositoryInterface $resourceOrderRepository;

	public function __construct()
	{
		$this->favoritesRepository = Container::getFavoritesRepository();
		$this->resourceOrderRepository = Container::getResourceOrderRepository();
	}

	public function __invoke(SetResourceOrderCommand $command): void
	{
		$resourceIds = $this->resolveOrder($command);
		if ($resourceIds === null)
		{
			return;
		}

		try
		{
			$this->resourceOrderRepository->setOrder($command->managerId, $resourceIds);
		}
		catch (Exception $e)
		{
			throw new SetResourceOrderException(previous: $e);
		}
	}

	/**
	 * The order to write, or null when the request turned out to say nothing about the order.
	 *
	 * An empty request is the only way back to the default order and travels on as it came. A
	 * request that named resources and lost all of them to the visibility filter is a different
	 * thing: the composition changed under the request, and erasing the whole order over that race
	 * would throw away weights nobody asked to drop.
	 *
	 * @return int[]|null
	 */
	private function resolveOrder(SetResourceOrderCommand $command): array|null
	{
		if ($command->resourcesIds === [])
		{
			return [];
		}

		$uniqueIds = array_values(array_unique($command->resourcesIds));

		$resourceIds = $this->filterVisible(
			$command->resourcesIds,
			$this->favoritesRepository->getVisibleResourceIds($command->managerId, $uniqueIds),
		);

		return $resourceIds === [] ? null : $resourceIds;
	}

	/**
	 * Keeps the requested order, drops duplicates and ids the manager does not see.
	 *
	 * @param int[] $resourcesIds
	 * @param int[] $visibleResourceIds
	 * @return int[]
	 */
	private function filterVisible(array $resourcesIds, array $visibleResourceIds): array
	{
		$visible = array_flip($visibleResourceIds);
		$ordered = [];

		foreach ($resourcesIds as $resourceId)
		{
			if (isset($visible[$resourceId]))
			{
				$ordered[$resourceId] = $resourceId;
			}
		}

		return array_values($ordered);
	}
}
