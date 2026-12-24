<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Crm;

use Bitrix\Crm\V2\Public\Entity\Item\Deal;
use Bitrix\Crm\V2\Public\Entity\Item\ProductRow;
use Bitrix\Crm\V2\Public\EntityType;
use Bitrix\Crm\V2\Public\Provider\Item\AccessMode;
use Bitrix\Crm\V2\Public\Provider\Item\DealProvider;
use Bitrix\Crm\V2\Public\Provider\Item\Param\ItemSelect;
use Bitrix\Crm\V2\Public\Provider\Item\ProductRow\Param\ProductRowFilter;
use Bitrix\Crm\V2\Public\Provider\Item\ProductRow\Param\ProductRowSort;
use Bitrix\Crm\V2\Public\Provider\Item\ProductRow\ProductRowProvider;
use Bitrix\Main\Loader;

/**
 * The product rows of a deal, read with the CRM permissions of the user through CRM V2 Public: the product row
 * provider for one deal, the deal provider with its product rows for several deals at once. A visit keeps the
 * identifier of a row: the products tab of a deal saves its rows with their identifiers, so a row keeps its
 * identifier until it is removed from the deal.
 *
 * @phpstan-type DealProductRow array{
 *     productRowId: int,
 *     productId: int,
 *     name: string,
 *     measure: string|null,
 *     quantity: float,
 * }
 */
class DealProductReader
{
	/**
	 * The rows of the deal in the order of the deal.
	 *
	 * @return list<DealProductRow> no rows when crm is absent, the deal is gone or the user may not read it
	 */
	public function rows(int $userId, int $dealId): array
	{
		if ($dealId <= 0 || !Loader::includeModule('crm'))
		{
			return [];
		}

		$result = (new ProductRowProvider($userId))->getList(
			EntityType::deal(),
			new ProductRowFilter($dealId),
			new ProductRowSort([ProductRowSort::FIELD_SORT => 'ASC']),
		);
		if (!$result->isSuccess())
		{
			return [];
		}

		return $this->present($result->getData()[ProductRowProvider::DATA_PRODUCT_ROWS]->getAll());
	}

	/**
	 * The rows of several deals in the order of each deal, read in one pass: the deals with the read permission of
	 * the user and their rows in one query, so the check per deal stays and the queries do not grow with the deals.
	 *
	 * @param list<int> $dealIds
	 * @return array<int, list<DealProductRow>> by deal identifier; a deal that is gone or the user may not read is
	 *     absent, a deal without rows has an empty list
	 */
	public function rowsByDeals(int $userId, array $dealIds): array
	{
		$dealIds = array_values(array_unique(array_filter(
			array_map('intval', $dealIds),
			static fn (int $dealId): bool => $dealId > 0,
		)));
		if ($dealIds === [] || !Loader::includeModule('crm'))
		{
			return [];
		}

		$deals = (new DealProvider())
			->withAccessCheck($userId, AccessMode::Filter)
			->getByIds($dealIds, (new ItemSelect('id'))->withProductRows())
		;

		$rowsByDeal = [];
		foreach ($deals as $deal)
		{
			if (!$deal instanceof Deal || !$deal->canRead())
			{
				continue;
			}

			$rowsByDeal[(int)$deal->getId()] = $this->present($deal->getProductRows()?->getAll() ?? []);
		}

		return $rowsByDeal;
	}

	/**
	 * @param iterable<ProductRow> $productRows
	 * @return list<DealProductRow>
	 */
	private function present(iterable $productRows): array
	{
		$rows = [];
		foreach ($productRows as $row)
		{
			$rowId = (int)$row->getId();
			if ($rowId <= 0)
			{
				continue;
			}

			$measure = $row->getMeasureName();
			$rows[] = [
				'productRowId' => $rowId,
				'productId' => (int)$row->getProductId(),
				'name' => (string)$row->getName(),
				'measure' => $measure === null || $measure === '' ? null : $measure,
				'quantity' => $row->getQuantity(),
			];
		}

		return $rows;
	}
}
