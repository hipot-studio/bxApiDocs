<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Duplicate\Selection;

use Bitrix\Crm\Filter\RelatedEntity\GridFilterApplier;
use Bitrix\Crm\Service\Factory;
use Bitrix\Crm\Service\UserPermissions;

/**
 * The modern read path: invoices, documents, smart processes — everything
 * `\CCrmOwnerType::isUseDynamicTypeBasedApproach()` answers true for. Permissions are applied by
 * `Factory::getItemsFilteredByPermissions()` in the same query as the limit and the cursor.
 */
final class FactoryItemSelector implements ItemSelector
{
	public function __construct(
		private readonly Factory $factory,
		private readonly array $select,
	)
	{
	}

	public function getPortion(SelectionSnapshot $snapshot, int $userId, int $cursorId, int $limit): SelectionPage
	{
		if ($userId <= 0)
		{
			return new SelectionPage([], []);
		}

		$parameters = ['filter' => $this->buildFilter($snapshot, $cursorId)];
		GridFilterApplier::getDefault()->apply($parameters, $snapshot->entityTypeId);

		$items = $this->factory->getItemsFilteredByPermissions(
			[
				'select' => $this->select,
				'filter' => $parameters['filter'],
				'runtime' => $parameters['runtime'] ?? [],
				'order' => ['ID' => 'ASC'],
				'limit' => $limit,
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);

		// A single query returns items directly here — no separate id lookup precedes it — so
		// there is no window for a record to vanish between "selected" and "loaded" the way there
		// is on the legacy path: ids and itemsById always agree.
		$ids = [];
		$itemsById = [];
		foreach ($items as $item)
		{
			$ids[] = $item->getId();
			$itemsById[$item->getId()] = $item;
		}

		return new SelectionPage($ids, $itemsById);
	}

	public function count(SelectionSnapshot $snapshot, int $userId): int
	{
		if ($userId <= 0)
		{
			return 0;
		}

		$parameters = ['filter' => $this->buildFilter($snapshot, 0)];
		GridFilterApplier::getDefault()->apply($parameters, $snapshot->entityTypeId);

		// Not a mirror image of getPortion(): the counter takes the filter as its first argument,
		// not the whole parameter set, and the runtime fields the applier has just created go in a
		// separate fourth argument (crm/lib/Service/Factory.php:777).
		return $this->factory->getItemsCountFilteredByPermissions(
			$parameters['filter'],
			$userId,
			UserPermissions::OPERATION_READ,
			$parameters['runtime'] ?? [],
		);
	}

	public function getItemsByIds(int $userId, array $itemIds): array
	{
		if ($userId <= 0 || $itemIds === [])
		{
			return [];
		}

		return $this->factory->getItemsFilteredByPermissions(
			[
				'select' => $this->select,
				'filter' => ['@ID' => $itemIds],
				'order' => ['ID' => 'ASC'],
			],
			$userId,
			UserPermissions::OPERATION_READ,
		);
	}

	private function buildFilter(SelectionSnapshot $snapshot, int $cursorId): array
	{
		$filter = $snapshot->filter;
		if ($cursorId > 0)
		{
			$filter['>ID'] = $cursorId;
		}

		return $filter;
	}
}

