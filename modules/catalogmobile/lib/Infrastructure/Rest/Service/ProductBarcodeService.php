<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\StoreBarcodeTable;
use Bitrix\Catalog\v2\IoC\ServiceContainer;

/**
 * Finds a product of the catalog by the barcode a scanner has read.
 */
final class ProductBarcodeService
{
	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * Matching is exact: no trimming, no normalizing, no dropping of the check digit and no search by
	 * prefix. Scanning breaks on any of those.
	 *
	 * Barcodes of document rows take no part here - only the barcode of the catalog is searched.
	 *
	 * @return int|null id of the trade offer, empty when nothing carries that barcode
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 */
	public function findProductIdByBarcode(string $barcode): ?int
	{
		$this->accessSupport->assertCatalogRead();

		// Several products may carry one barcode, and the first row of them is the answer. "First" is
		// spelled out by the order rather than left to the storage, so one barcode always answers with
		// one and the same product; the row asked for is the one row that is read.
		$row = StoreBarcodeTable::getList([
			'select' => ['PRODUCT_ID'],
			'filter' => [
				'=BARCODE' => $barcode,
			],
			'order' => ['ID' => 'ASC'],
			'limit' => 1,
		])->fetch();

		$productId = $row ? (int)$row['PRODUCT_ID'] : null;

		// A product of an information block closed to the caller answers as no product at all. Otherwise
		// the scanner would be a way of walking the catalog: a barcode is short enough to be guessed, and
		// the id it answers with is what the rest of the resource reads a product by.
		return $productId !== null && $this->canReadProduct($productId) ? $productId : null;
	}

	/**
	 * The right of the information block over the offer, asked of the product it belongs to - the element
	 * the catalog gates by. An offer standing for itself is asked about directly.
	 */
	private function canReadProduct(int $variationId): bool
	{
		$variation = ServiceContainer::getRepositoryFacade()?->loadVariation($variationId);
		if ($variation === null)
		{
			return false;
		}

		$element = $variation->getParent() ?? $variation;

		return $this->accessSupport->canReadElement((int)$element->getIblockId(), (int)$element->getId());
	}
}
