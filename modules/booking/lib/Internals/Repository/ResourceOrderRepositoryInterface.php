<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

interface ResourceOrderRepositoryInterface
{
	/**
	 * @return int[] resource ids ordered by the manager's personal order
	 */
	public function getResourceIds(int $managerId): array;

	/**
	 * Reassigns the weights of the resources it is given and leaves the weights of the manager's
	 * other resources alone: one that is missing from $resourceIds stays right after the given
	 * resource it followed, and goes to the front when it followed none.
	 *
	 * An empty list is not an order naming nobody but the reset to the default order: it drops
	 * every weight of the manager, the carried over ones included.
	 *
	 * @param int[] $resourceIds new order of the resources the caller knows about
	 */
	public function setOrder(int $managerId, array $resourceIds): void;

	/**
	 * Puts $resourceId right after $afterResourceId, or at the front when there is no anchor.
	 *
	 * Only the resources lying between the old and the new place change their weight; the rest keep
	 * theirs. Positions are counted over every row of the manager, hidden resources included: their
	 * weight outlives their absence from the grid, and it has to survive a move of a neighbour.
	 *
	 * $materializeResourceIds are handed a weight first, in the same transaction: a move that had to
	 * materialize and then failed would otherwise leave the weights behind without the move.
	 *
	 * @param int[] $materializeResourceIds resources to weigh before the move, in display order
	 */
	public function moveAfter(
		int $managerId,
		int $resourceId,
		int|null $afterResourceId,
		array $materializeResourceIds = [],
	): void;

	/**
	 * @param int[] $resourceIds
	 */
	public function removeByResourceIds(array $resourceIds): void;
}
