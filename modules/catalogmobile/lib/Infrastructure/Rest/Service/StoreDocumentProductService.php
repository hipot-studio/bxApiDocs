<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Service;

use Bitrix\Catalog\v2\IoC\ServiceContainer;
use Bitrix\Catalog\v2\Sku\BaseSku;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\ProductFromWizardDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\StoreDto;
use Bitrix\CatalogMobile\InventoryControl\DataProvider\DocumentProducts\Facade;
use Bitrix\CatalogMobile\InventoryControl\DataProvider\DocumentProducts\Product\ConvertCurrency;
use Bitrix\CatalogMobile\InventoryControl\Dto\DocumentProductRecord;
use Bitrix\CatalogMobile\InventoryControl\Dto\ProductFromWizard;
use Bitrix\CatalogMobile\InventoryControl\Dto\Store;
use Bitrix\Rest\V3\Exception\EntityNotFoundException;
use Bitrix\Rest\V3\Exception\Validation\InvalidRequestFieldTypeException;

/**
 * Builds a document product row for the V3 layer.
 *
 * The row itself is assembled by the domain facade, the same one the old layer calls: the enrichment
 * order (prices, sku, sections, stores, barcodes) is domain behaviour and stays there untouched.
 * What belongs here are the checks on the way in and the access rules the V3 contract adds on the way out.
 */
final class StoreDocumentProductService
{
	public function __construct(private readonly AccessSupport $accessSupport)
	{
	}

	/**
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function loadProductModel(
		int $productId,
		?int $documentId = null,
		?string $documentType = null,
	): DocumentProductRecord
	{
		$this->accessSupport->assertCatalogRead();
		$this->accessSupport->assertDocumentModifyAccess($documentId, $documentType);
		$variation = $this->loadExistingVariation($productId);

		try
		{
			$record = Facade::loadProductModel($productId, $documentId, $documentType, $variation);
		}
		catch (\DomainException)
		{
			// The domain reports a missing document this way. The access check above answers the same
			// way, so a document that went missing between the two is not told apart from a foreign one.
			throw new EntityNotFoundException((int)$documentId);
		}

		return $this->applyAccessRestrictions($record);
	}

	/**
	 * The second way to build the same row: out of the fields the wizard collects step by step.
	 *
	 * The row comes out poorer than the one built out of a product - no tax, no stock, no offer tree -
	 * because the wizard has none of that yet. Both rows land in the same list on the client, and the
	 * client works with that.
	 *
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function buildModelFromWizard(
		ProductFromWizardDto $product,
		?int $documentId = null,
		?string $documentType = null,
	): DocumentProductRecord
	{
		$this->accessSupport->assertCatalogRead();
		$this->accessSupport->assertDocumentModifyAccess($documentId, $documentType);
		$variation = $this->loadExistingVariation((int)$product->id);

		try
		{
			$record = Facade::buildProductModelFromWizard(
				$this->toDomainProduct($product),
				$documentId,
				$documentType,
				$variation,
			);
		}
		catch (\DomainException)
		{
			throw new EntityNotFoundException((int)$documentId);
		}

		return $this->applyAccessRestrictions($record);
	}

	/**
	 * Expresses the prices of the given rows in another currency.
	 *
	 * The rows are what the caller sent, so the access rules are applied before the conversion: a price
	 * the caller may not see leaves without a currency and is therefore left alone by the conversion.
	 *
	 * @param array $items rows of a document as the caller sent them
	 * @return DocumentProductRecord[]
	 * @throws \Bitrix\Rest\V3\Exception\AccessDeniedException
	 * @throws EntityNotFoundException
	 */
	public function convertCurrency(
		array $items,
		string $currencyId,
		?int $documentId = null,
		?string $documentType = null,
	): array
	{
		$this->accessSupport->assertCatalogRead();
		$this->accessSupport->assertDocumentModifyAccess($documentId, $documentType);

		$records = [];
		foreach ($items as $item)
		{
			// A row that is not a row is refused rather than cast into one: a number, a string or nothing
			// at all becomes an empty record, and the answer would hand it back looking like a converted
			// row - an empty id and zeroes the caller cannot tell from a real result.
			if (!is_array($item))
			{
				throw new InvalidRequestFieldTypeException('items', 'array');
			}

			$records[] = $this->applyAccessRestrictions(DocumentProductRecord::make($item));
		}

		return (new ConvertCurrency($currencyId))->enrich($records);
	}

	/**
	 * Rules the V3 contract adds over the domain row.
	 *
	 * Purchase price is closed by its own permission, and a source store the caller may not view leaves
	 * with neither its title nor its stock. Both are deliberate divergences from V1, where the row carries
	 * everything the assembly happened to find.
	 */
	public function applyAccessRestrictions(DocumentProductRecord $record): DocumentProductRecord
	{
		if (is_array($record->price) && !$this->accessSupport->canViewPurchasePrice())
		{
			$price = $record->price;
			$price['purchase'] = null;
			$record->price = $price;
		}

		$record->hasStoreFromAccess = $this->hasStoreAccess($record->storeFromId);
		if (!$record->hasStoreFromAccess)
		{
			$record->storeFromId = null;
			$record->storeFrom = null;
			$record->storeFromAmount = 0.0;
			$record->storeFromAvailableAmount = 0.0;
		}

		$record->hasStoreToAccess = $this->hasStoreAccess($record->storeToId);
		if (!$record->hasStoreToAccess)
		{
			$record->storeToId = null;
			$record->storeTo = null;
			$record->storeToAmount = 0.0;
			$record->storeToAvailableAmount = 0.0;
		}

		return $record;
	}

	/**
	 * Hands the fields of the wizard over to the domain.
	 *
	 * The names are assigned one by one rather than passed as an array: the domain record renames the
	 * keys it is given, and a name that has already been renamed here would not survive the second pass.
	 */
	private function toDomainProduct(ProductFromWizardDto $product): ProductFromWizard
	{
		$domainProduct = new ProductFromWizard();

		$domainProduct->id = $product->id;
		$domainProduct->wizardUniqid = $product->wizardUniqid;
		$domainProduct->name = $product->name;
		$domainProduct->barcode = $product->barcode;
		$domainProduct->amount = $product->amount;
		$domainProduct->purchasingPrice = $product->purchasingPrice->toArray();
		$domainProduct->basePrice = $product->basePrice->toArray();
		$domainProduct->documentCurrency = $product->documentCurrency;
		$domainProduct->measureCode = $product->measureCode;
		$domainProduct->section = $product->section;
		$domainProduct->storeFrom = self::toDomainStore($product->storeFrom);
		$domainProduct->storeTo = self::toDomainStore($product->storeTo);

		return $domainProduct;
	}

	/**
	 * A store the wizard did not fill in stays absent: an empty store would take its place in the row.
	 */
	private static function toDomainStore(?StoreDto $store): ?Store
	{
		return $store === null ? null : Store::make($store->toArray());
	}

	/**
	 * An empty store is not a refusal: a row without a store is a legitimate state of the row.
	 */
	private function hasStoreAccess(mixed $storeId): bool
	{
		$storeId = (int)$storeId;

		return $storeId <= 0 || $this->accessSupport->canViewStore($storeId);
	}

	/**
	 * The assembly reads the variation without checking it was found, so an unknown product would bring
	 * the whole request down. The check stands before the assembly, and the variation it read is handed
	 * over so that the assembly works with it rather than reading the same one again.
	 *
	 * @throws EntityNotFoundException
	 */
	private function loadExistingVariation(int $productId): BaseSku
	{
		$variation = $productId > 0
			? ServiceContainer::getRepositoryFacade()->loadVariation($productId)
			: null
		;

		if ($variation === null || !$this->canReadVariation($variation))
		{
			// A product of an information block closed to the caller answers as a product that is not
			// there: the right to read the catalog is held by the whole of it and lets no one into a
			// block of it on its own.
			throw new EntityNotFoundException($productId);
		}

		return $variation;
	}

	/**
	 * The right of the information block over the offer, asked of the product it belongs to - the element
	 * the catalog gates by. An offer standing for itself is asked about directly.
	 */
	private function canReadVariation(BaseSku $variation): bool
	{
		$element = $variation->getParent() ?? $variation;

		return $this->accessSupport->canReadElement((int)$element->getIblockId(), (int)$element->getId());
	}
}
