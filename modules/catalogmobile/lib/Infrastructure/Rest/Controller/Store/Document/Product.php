<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Store\Document;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\DocumentProductDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\ProductFromWizardDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\ProductBatchLimits;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\BuildProductModelFromWizardRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\ConvertProductsCurrencyRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\LoadProductModelRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\StoreDocumentProductService;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Exception\Validation\RequestValidationException;
use Bitrix\Rest\V3\Interaction\Response\GetResponse;
use Bitrix\Rest\V3\Interaction\Response\ListResponse;

Loc::loadMessages(__FILE__);

#[DtoType(DocumentProductDto::class)]
class Product extends AbstractController
{
	/**
	 * Builds a document product row out of a product of the catalog.
	 *
	 * @restMethod catalogmobile.store.document.product.loadmodel
	 */
	public function loadModelAction(
		LoadProductModelRequest $request,
		StoreDocumentProductService $productService,
	): GetResponse
	{
		$record = $productService->loadProductModel(
			$request->productId,
			$request->documentId,
			$request->documentType,
		);

		return new GetResponse(
			$this->getDtoMapper()->mapOne($record, $request->select?->getStructuredList() ?? []),
		);
	}

	/**
	 * Builds a document product row out of the fields of the product wizard.
	 *
	 * @restMethod catalogmobile.store.document.product.buildmodelfromwizard
	 */
	public function buildModelFromWizardAction(
		BuildProductModelFromWizardRequest $request,
		StoreDocumentProductService $productService,
	): GetResponse
	{
		$record = $productService->buildModelFromWizard(
			ProductFromWizardDto::fromWizardFields($request->fields),
			$request->documentId,
			$request->documentType,
		);

		return new GetResponse(
			$this->getDtoMapper()->mapOne($record, $request->select?->getStructuredList() ?? []),
		);
	}

	/**
	 * Expresses the prices of the given rows in another currency of the document.
	 *
	 * Whole rows come back rather than prices alone: the caller takes the price out of the answer and
	 * matches the rows by their id.
	 *
	 * @restMethod catalogmobile.store.document.product.convertcurrency
	 */
	public function convertCurrencyAction(
		ConvertProductsCurrencyRequest $request,
		StoreDocumentProductService $productService,
	): ListResponse
	{
		// A set of prices converted in part is indistinguishable from a whole one, so an oversized
		// input is refused instead of being silently cut short.
		if (count($request->items) > ProductBatchLimits::MAX_ITEMS)
		{
			throw new RequestValidationException([
				new Error(
					(string)Loc::getMessage(
						'CATALOGMOBILE_INFRASTRUCTURE_REST_CONTROLLER_STORE_DOCUMENT_PRODUCT_ERROR_TOO_MANY_ITEMS',
						['#LIMIT#' => ProductBatchLimits::MAX_ITEMS],
					),
					'items',
				),
			]);
		}

		$records = $productService->convertCurrency(
			$request->items,
			$request->currencyId,
			$request->documentId,
			$request->documentType,
		);

		return new ListResponse(
			$this->getDtoMapper()->mapCollection($records, $request->select?->getStructuredList() ?? []),
		);
	}
}
