<?php

declare(strict_types=1);

namespace Bitrix\Booking\Command\ResourceOrder;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Exception\ResourceOrder\SetResourceOrderException;
use Bitrix\Booking\Internals\Repository\FavoritesRepositoryInterface;
use Bitrix\Booking\Internals\Repository\ResourceOrderRepositoryInterface;

class MoveResourceOrderCommandHandler
{
	private FavoritesRepositoryInterface $favoritesRepository;
	private ResourceOrderRepositoryInterface $resourceOrderRepository;

	public function __construct()
	{
		$this->favoritesRepository = Container::getFavoritesRepository();
		$this->resourceOrderRepository = Container::getResourceOrderRepository();
	}

	public function __invoke(MoveResourceOrderCommand $command): void
	{
		if (!$this->isVisible($command))
		{
			return;
		}

		try
		{
			$this->resourceOrderRepository->moveAfter(
				$command->managerId,
				$command->resourceId,
				$command->afterResourceId,
				$this->resourcesToWeigh($command),
			);
		}
		catch (Exception $e)
		{
			throw new SetResourceOrderException(previous: $e);
		}
	}

	/**
	 * A resource the manager does not see can be neither the moved one nor the anchor: the request
	 * is dropped whole rather than half applied.
	 */
	private function isVisible(MoveResourceOrderCommand $command): bool
	{
		$requested = [$command->resourceId];
		if ($command->afterResourceId !== null)
		{
			$requested[] = $command->afterResourceId;
		}

		$visible = $this->favoritesRepository->getVisibleResourceIds($command->managerId, $requested);

		return count(array_unique($visible)) === count(array_unique($requested));
	}

	/**
	 * Resources the move needs weighed, in the order they are shown; empty when the stored order
	 * already knows both of them.
	 *
	 * A manager who never reordered anything has no rows at all, and there is nothing to shift
	 * between. Weights are handed out in the order the reading rule shows the resources - ascending
	 * id after the weighted ones - so materializing changes nothing the manager can see.
	 *
	 * Only the resources the move actually needs get a weight: everything up to the anchor, plus the
	 * moved one. What lies past the anchor keeps hanging in the tail by the reading rule, and writing
	 * it down would cost a row per resource of the portal for no gain.
	 *
	 * The list travels on to the repository rather than being written here: weighing and moving belong
	 * to one transaction, and this handler has no way to open one around two calls.
	 *
	 * @return int[]
	 */
	private function resourcesToWeigh(MoveResourceOrderCommand $command): array
	{
		$weighted = array_flip($this->resourceOrderRepository->getResourceIds($command->managerId));

		$movedNeedsWeight = !isset($weighted[$command->resourceId]);
		$anchorNeedsWeight = $command->afterResourceId !== null
			&& !isset($weighted[$command->afterResourceId])
		;

		if (!$movedNeedsWeight && !$anchorNeedsWeight)
		{
			return [];
		}

		$weightless = array_values(array_filter(
			$this->favoritesRepository->getVisibleResourceIds($command->managerId),
			static fn(int $resourceId): bool => !isset($weighted[$resourceId]),
		));

		sort($weightless);

		return $this->takeUpToAnchor($weightless, $command);
	}

	/**
	 * Weightless resources up to the anchor, with the moved one appended when it lies past it.
	 *
	 * @param int[] $weightless
	 * @return int[]
	 */
	private function takeUpToAnchor(array $weightless, MoveResourceOrderCommand $command): array
	{
		if ($command->afterResourceId === null)
		{
			return in_array($command->resourceId, $weightless, true) ? [$command->resourceId] : [];
		}

		$anchorAt = array_search($command->afterResourceId, $weightless, true);
		if ($anchorAt === false)
		{
			return in_array($command->resourceId, $weightless, true) ? [$command->resourceId] : [];
		}

		$needed = array_slice($weightless, 0, $anchorAt + 1);
		if (in_array($command->resourceId, $weightless, true) && !in_array($command->resourceId, $needed, true))
		{
			$needed[] = $command->resourceId;
		}

		return $needed;
	}
}
