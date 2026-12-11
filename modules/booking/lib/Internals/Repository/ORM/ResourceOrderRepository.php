<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository\ORM;

use Bitrix\Booking\Internals\Container;
use Bitrix\Booking\Internals\Exception\Exception;
use Bitrix\Booking\Internals\Model\ResourceOrderTable;
use Bitrix\Booking\Internals\Repository\ResourceOrderRepositoryInterface;
use Bitrix\Main\Application;

class ResourceOrderRepository implements ResourceOrderRepositoryInterface
{
	public function getResourceIds(int $managerId): array
	{
		$rows = ResourceOrderTable::query()
			->setSelect(['RESOURCE_ID'])
			->where('MANAGER_ID', '=', $managerId)
			->setOrder(['SORT' => 'ASC'])
			->exec()
			->fetchAll()
		;

		return array_map(static fn(array $row): int => (int)$row['RESOURCE_ID'], $rows);
	}

	public function setOrder(int $managerId, array $resourceIds): void
	{
		Container::getTransactionHandler()->handle(
			fn: function() use ($managerId, $resourceIds) {
				$storedIds = $this->lockOrder($managerId);

				// an empty list is the way back to the default order, not an order naming nobody
				$order = $resourceIds === []
					? []
					: $this->mergeWithStoredOrder($storedIds, $resourceIds)
				;

				ResourceOrderTable::deleteByFilter([
					'=MANAGER_ID' => $managerId,
				]);

				ResourceOrderTable::insertIgnoreMulti($this->prepareRows($managerId, $order));
			},
			errType: Exception::class,
		);
	}

	public function moveAfter(
		int $managerId,
		int $resourceId,
		int|null $afterResourceId,
		array $materializeResourceIds = [],
	): void
	{
		Container::getTransactionHandler()->handle(
			fn: function() use ($managerId, $resourceId, $afterResourceId, $materializeResourceIds) {
				$this->writeWeights($managerId, $materializeResourceIds);

				$weights = $this->lockWeights($managerId);
				if (!isset($weights[$resourceId]))
				{
					return;
				}

				$from = $weights[$resourceId];
				$to = $afterResourceId === null ? 0 : ($weights[$afterResourceId] ?? null);
				if ($to === null)
				{
					return;
				}

				// an anchor ahead of the resource closes up by one once the resource leaves its slot,
				// so the place right after it is the anchor's own weight; an anchor behind keeps its
				// weight, and the place right after it is one higher
				if ($afterResourceId !== null && $to < $from)
				{
					$to++;
				}

				if ($to === $from)
				{
					return;
				}

				$this->shiftRange($managerId, $from, $to);
				$this->setWeight($managerId, $resourceId, $to);
			},
			errType: Exception::class,
		);
	}

	/**
	 * Appends the given resources to the manager's order, after everything that already has a weight.
	 *
	 * A manager who never reordered anything has no rows at all: the grid holds his resources by the
	 * reading rule alone - weighted first, then the weightless by ascending id. There is nothing to
	 * shift between until that rule is written down, so the first move writes it down.
	 *
	 * @param int[] $resourceIds
	 */
	private function writeWeights(int $managerId, array $resourceIds): void
	{
		if ($resourceIds === [])
		{
			return;
		}

		$weights = $this->lockWeights($managerId);
		$sort = $weights === [] ? 0 : (max($weights) + 1);
		$rows = [];

		foreach ($resourceIds as $resourceId)
		{
			$rows[] = [
				'MANAGER_ID' => $managerId,
				'RESOURCE_ID' => (int)$resourceId,
				'SORT' => $sort++,
			];
		}

		ResourceOrderTable::insertIgnoreMulti($rows);
	}

	/**
	 * Resources of the manager in their stored order, locked until the transaction ends.
	 *
	 * @return int[]
	 */
	private function lockOrder(int $managerId): array
	{
		return array_keys($this->lockWeights($managerId));
	}

	/**
	 * Weight of every resource of the manager, keyed by resource, by ascending weight.
	 *
	 * These are the values the rows actually carry, not their positions in the ordered list. Deleting
	 * a resource takes its row away and leaves a gap in the numbering, and a shift computed over
	 * positions would then address rows that hold different numbers.
	 *
	 * The rows are locked until the transaction ends because every caller writes back what it worked
	 * out from this read, and two overlapping requests over one snapshot would each address rows the
	 * other had already moved.
	 *
	 * @return array<int, int>
	 */
	private function lockWeights(int $managerId): array
	{
		$connection = Application::getConnection();
		$table = $connection->getSqlHelper()->quote(ResourceOrderTable::getTableName());

		$rows = $connection->query(
			"SELECT RESOURCE_ID, SORT FROM {$table}"
			. ' WHERE MANAGER_ID = ' . (int)$managerId
			. ' ORDER BY SORT ASC'
			. ' FOR UPDATE'
		)->fetchAll();

		$weights = [];

		foreach ($rows as $row)
		{
			$weights[(int)$row['RESOURCE_ID']] = (int)$row['SORT'];
		}

		return $weights;
	}

	/**
	 * Closes the gap the moved resource leaves behind and opens one where it lands.
	 *
	 * The manager condition belongs in the same statement as the range: personal orders are
	 * independent, and a range condition on its own would walk over everybody else's.
	 */
	private function shiftRange(int $managerId, int $from, int $to): void
	{
		$connection = Application::getConnection();
		$helper = $connection->getSqlHelper();
		$table = $helper->quote(ResourceOrderTable::getTableName());

		[$step, $low, $high] = $from < $to ? [-1, $from + 1, $to] : [1, $to, $from - 1];

		$connection->queryExecute(
			"UPDATE {$table} SET SORT = SORT + {$step}"
			. ' WHERE MANAGER_ID = ' . (int)$managerId
			. ' AND SORT BETWEEN ' . (int)$low . ' AND ' . (int)$high
		);
	}

	private function setWeight(int $managerId, int $resourceId, int $sort): void
	{
		$connection = Application::getConnection();
		$table = $connection->getSqlHelper()->quote(ResourceOrderTable::getTableName());

		$connection->queryExecute(
			"UPDATE {$table} SET SORT = " . (int)$sort
			. ' WHERE MANAGER_ID = ' . (int)$managerId
			. ' AND RESOURCE_ID = ' . (int)$resourceId
		);
	}

	public function removeByResourceIds(array $resourceIds): void
	{
		if (empty($resourceIds))
		{
			return;
		}

		ResourceOrderTable::deleteByFilter([
			'@RESOURCE_ID' => $resourceIds,
		]);
	}

	/**
	 * A non-empty request reorders the resources it names and says nothing about the rest, so the
	 * rest keep their weights. A stored resource the request left out stays right after the named
	 * resource it followed, and goes to the front when it followed none.
	 *
	 * The client folds a hidden resource back into the grid by the same rule (`mergeOrder()` in
	 * booking.lib.resources), and hiding a resource sends no order at all, so until the next reload
	 * the client is the only one who knows where the hidden resource lies. The two rules have to
	 * agree, or a reload moves a column the manager never touched.
	 *
	 * @param int[] $storedIds
	 * @param int[] $resourceIds
	 * @return int[]
	 */
	private function mergeWithStoredOrder(array $storedIds, array $resourceIds): array
	{
		if ($storedIds === [])
		{
			return $resourceIds;
		}

		$named = array_flip($resourceIds);
		$omittedHead = [];
		$omittedAfter = [];
		$precedingNamedId = null;

		foreach ($storedIds as $storedId)
		{
			if (isset($named[$storedId]))
			{
				$precedingNamedId = $storedId;
			}
			elseif ($precedingNamedId === null)
			{
				$omittedHead[] = $storedId;
			}
			else
			{
				$omittedAfter[$precedingNamedId][] = $storedId;
			}
		}

		$merged = $omittedHead;
		foreach ($resourceIds as $resourceId)
		{
			$merged[] = $resourceId;

			foreach ($omittedAfter[$resourceId] ?? [] as $omittedId)
			{
				$merged[] = $omittedId;
			}
		}

		return $merged;
	}

	private function prepareRows(int $managerId, array $resourceIds): array
	{
		$rows = [];

		foreach (array_values($resourceIds) as $sort => $resourceId)
		{
			$rows[] = [
				'MANAGER_ID' => $managerId,
				'RESOURCE_ID' => (int)$resourceId,
				'SORT' => $sort,
			];
		}

		return $rows;
	}
}
