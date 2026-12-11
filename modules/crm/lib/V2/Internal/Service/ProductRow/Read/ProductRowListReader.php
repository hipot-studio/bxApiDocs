<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\ProductRow\Read;

use Bitrix\Crm\ProductRowTable;
use Bitrix\Crm\V2\Internal\Integration\Catalog\ProductDictionary;
use Bitrix\Crm\V2\Public\Entity\ProductRow\ProductRowView;
use Bitrix\Crm\V2\Public\Entity\ProductRow\ProductRowViewCollection;
use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListFilter;
use Bitrix\Crm\V2\Public\Provider\ProductRow\Param\ProductRowListSort;
use Bitrix\Main\Provider\Params\PagerInterface;

class ProductRowListReader
{
	public function __construct(private readonly ProductDictionary $dictionary = new ProductDictionary())
	{
	}

	public function findAll(
		ProductRowListFilter $filter,
		ProductRowListSort $sort,
		PagerInterface $pager,
	): ProductRowViewCollection
	{
		$result = new ProductRowViewCollection();
		$ids = $filter->getIds();
		$productIds = $filter->getProductIds();
		if ($ids === [] || $productIds === [])
		{
			return $result;
		}

		$query = ProductRowTable::query();
		$query->setSelect([
			'ID', 'OWNER_ID', 'OWNER_TYPE', 'PRODUCT_ID', 'PRODUCT_NAME',
			'PRICE', 'QUANTITY', 'DISCOUNT_TYPE_ID', 'DISCOUNT_RATE', 'DISCOUNT_SUM',
			'TAX_RATE', 'TAX_INCLUDED', 'MEASURE_CODE', 'MEASURE_NAME', 'SORT', 'TYPE',
		]);
		if ($filter->getOwnerId() !== null)
		{
			$query->where('OWNER_ID', $filter->getOwnerId());
		}
		if ($filter->getOwnerTypeId() !== null)
		{
			$query->where('OWNER_TYPE', \CCrmOwnerTypeAbbr::ResolveByTypeID($filter->getOwnerTypeId()));
		}
		if ($ids !== null)
		{
			$query->whereIn('ID', $ids);
		}
		if ($productIds !== null)
		{
			$query->whereIn('PRODUCT_ID', $productIds);
		}
		$rangeColumns = ['id' => 'ID', 'ownerId' => 'OWNER_ID', 'productId' => 'PRODUCT_ID'];
		foreach ($filter->getRanges() as $field => $bounds)
		{
			foreach ($bounds as [$operator, $value])
			{
				if ($operator === 'between')
				{
					$query->whereBetween($rangeColumns[$field], $value[0], $value[1]);
				}
				else
				{
					$query->where($rangeColumns[$field], $operator, $value);
				}
			}
		}
		$order = [];
		foreach ($sort->getRaw() as $field => $direction)
		{
			$order[$field === 'sort' ? 'SORT' : 'ID'] = $direction;
		}
		$query->setOrder($order)->setLimit($pager->getLimit())->setOffset($pager->getOffset());
		$rows = $query->fetchAll();

		$productIds = [];
		foreach ($rows as $row)
		{
			if ($row['PRODUCT_NAME'] === null && (int)$row['PRODUCT_ID'] > 0)
			{
				$productIds[(int)$row['PRODUCT_ID']] = (int)$row['PRODUCT_ID'];
			}
		}
		$names = $productIds === [] ? [] : $this->dictionary->getNames(array_values($productIds));
		foreach ($rows as $row)
		{
			$result->add(new ProductRowView(
				id: (int)$row['ID'],
				ownerId: (int)($row['OWNER_ID'] ?? 0),
				ownerTypeId: \CCrmOwnerTypeAbbr::ResolveTypeID((string)$row['OWNER_TYPE']),
				productId: $row['PRODUCT_ID'] === null ? null : (int)$row['PRODUCT_ID'],
				productName: $row['PRODUCT_NAME'] ?? $names[(int)$row['PRODUCT_ID']] ?? null,
				price: (float)$row['PRICE'],
				quantity: (float)$row['QUANTITY'],
				discountTypeId: $row['DISCOUNT_TYPE_ID'] === null ? null : (int)$row['DISCOUNT_TYPE_ID'],
				discountRate: $row['DISCOUNT_RATE'] === null ? null : (float)$row['DISCOUNT_RATE'],
				discountSum: (float)$row['DISCOUNT_SUM'],
				taxRate: $row['TAX_RATE'] === null ? null : (float)$row['TAX_RATE'],
				taxIncluded: $row['TAX_INCLUDED'] === null ? null : $row['TAX_INCLUDED'] === 'Y',
				measureCode: $row['MEASURE_CODE'] === null ? null : (int)$row['MEASURE_CODE'],
				measureName: $row['MEASURE_NAME'],
				sort: (int)($row['SORT'] ?? 0),
				productTypeId: $row['TYPE'] === null ? null : (int)$row['TYPE'],
			));
		}

		return $result;
	}
}
