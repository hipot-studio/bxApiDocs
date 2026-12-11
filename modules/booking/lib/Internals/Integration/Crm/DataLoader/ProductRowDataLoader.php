<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Crm\DataLoader;

use Bitrix\Booking\Entity\Booking\BookingSku;
use Bitrix\Booking\Entity\Booking\BookingSkuCollection;
use Bitrix\Crm\Currency;
use Bitrix\Main\Loader;

class ProductRowDataLoader
{
	// Caps the IN-list of a single product row query; 300 is the repository rule for large id lists
	// (.ai/knowledge-base/notes/backend/references/database.md).
	private const PRODUCT_ROW_CHUNK_SIZE = 300;

	public function loadForCollection(BookingSkuCollection ...$collections): void
	{
		if (!Loader::includeModule('crm'))
		{
			return;
		}

		$notEmptyCollections = array_filter(
			$collections,
			static function (BookingSkuCollection $collection) {
				if ($collection->isEmpty())
				{
					return false;
				}

				/** @var BookingSku $bookingSku */
				foreach ($collection->getCollectionItems() as $bookingSku)
				{
					if ($bookingSku->getProductRowId())
					{
						return true;
					}
				}

				return false;
			},
		);

		if (empty($notEmptyCollections))
		{
			return;
		}

		$productRowIds = $this->extractProductIds(...$notEmptyCollections);
		$prices = $this->getPricesByProductRowIds($productRowIds);

		$this->fillSkuData($notEmptyCollections, $prices);
	}

	/**
	 * Deal product row prices, with no entity collection involved.
	 *
	 * @param int[] $productRowIds
	 * @return array<int, float>
	 */
	public function getPricesByProductRowIds(array $productRowIds): array
	{
		if (!Loader::includeModule('crm'))
		{
			return [];
		}

		$productRowIds = array_values(array_filter(array_unique(array_map('intval', $productRowIds))));
		if (empty($productRowIds))
		{
			return [];
		}

		$prices = [];
		foreach (array_chunk($productRowIds, self::PRODUCT_ROW_CHUNK_SIZE) as $chunk)
		{
			$prices += $this->fetchPricesChunk($chunk);
		}

		return $prices;
	}

	public function getBaseCurrencyId(): string|null
	{
		if (!Loader::includeModule('crm'))
		{
			return null;
		}

		return Currency::getBaseCurrencyId();
	}

	/**
	 * @param int[] $productRowIds
	 * @return array<int, float>
	 */
	private function fetchPricesChunk(array $productRowIds): array
	{
		$productRowsQuery = \CCrmProductRow::GetList(
			arFilter: [
				'ID' => $productRowIds,
			],
			arSelectFields: ['ID', 'PRICE'],
		);

		$prices = [];
		while ($productRow = $productRowsQuery->Fetch())
		{
			if (!isset($productRow['PRICE']))
			{
				continue;
			}

			$prices[(int)$productRow['ID']] = (float)$productRow['PRICE'];
		}

		return $prices;
	}

	private function extractProductIds(BookingSkuCollection ...$collections): array
	{
		$productIds = [];
		foreach ($collections as $collection)
		{
			foreach ($collection as $bookingSku)
			{
				$productIds[] = $bookingSku->getProductRowId();
			}
		}

		return $productIds;
	}

	/**
	 * @param BookingSkuCollection[] $collections
	 * @param array<int, float> $prices
	 */
	private function fillSkuData(array $collections, array $prices): void
	{
		foreach ($collections as $collection)
		{
			if ($collection->isEmpty())
			{
				continue;
			}

			foreach ($collection as $bookingSku)
			{
				$productRowId = $bookingSku->getProductRowId();
				if (!$productRowId || !isset($prices[$productRowId]))
				{
					continue;
				}

				$bookingSku->setPrice($prices[$productRowId]);
				if (!$bookingSku->getCurrencyId())
				{
					$bookingSku->setCurrencyId($this->getBaseCurrencyId());
				}
			}
		}
	}
}
