<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Store\Product;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\ProductBarcodeDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\GetProductByBarcodeRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\ProductBarcodeService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;

#[DtoType(ProductBarcodeDto::class)]
class Barcode extends AbstractController
{
	/**
	 * Finds a product of the catalog by its barcode.
	 *
	 * A barcode nothing was found by answers with an empty id rather than with an error.
	 *
	 * @restMethod catalogmobile.store.product.barcode.get
	 */
	public function getAction(
		GetProductByBarcodeRequest $request,
		ProductBarcodeService $barcodeService,
	): GetResponse
	{
		$product = new ProductBarcodeDto();
		$product->id = $barcodeService->findProductIdByBarcode($request->barcode);

		return new GetResponse($product);
	}
}
