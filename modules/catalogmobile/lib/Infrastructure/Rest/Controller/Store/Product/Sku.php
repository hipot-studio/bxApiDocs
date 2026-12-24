<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Controller\Store\Product;

use Bitrix\CatalogMobile\Infrastructure\Rest\Controller\AbstractController;
use Bitrix\CatalogMobile\Infrastructure\Rest\Dto\SkuDto;
use Bitrix\CatalogMobile\Infrastructure\Rest\ProductBatchLimits;
use Bitrix\CatalogMobile\Infrastructure\Rest\Request\ListSkuRequest;
use Bitrix\CatalogMobile\Infrastructure\Rest\Structure\SkuCursorStructure;
use Bitrix\CatalogMobile\Infrastructure\Rest\Service\SkuCollectionService;
use Bitrix\Rest\V3\Attribute\DtoType;
use Bitrix\Rest\V3\Interaction\Response\TailResponse;

#[DtoType(SkuDto::class)]
class Sku extends AbstractController
{
	/**
	 * Lists the trade offers of the product the given variation belongs to.
	 *
	 * The size of the answer is set by the product card rather than by the caller, so an oversized
	 * listing is cut short and reported as continued instead of being refused: a legitimate product
	 * with many variations has to stay reachable. The rest of it is asked for by the cursor of the
	 * answer, given back as it was received.
	 *
	 * @restMethod catalogmobile.store.product.sku.list
	 */
	public function listAction(ListSkuRequest $request, SkuCollectionService $skuService): TailResponse
	{
		$fields = $request->select?->getStructuredList() ?? [];

		$limit = ProductBatchLimits::MAX_ITEMS;
		$rows = $skuService->listByVariation(
			$request->variationId,
			$limit + 1,
			$request->cursor?->getLastId() ?? 0,
			$fields,
		);

		$hasMore = count($rows) > $limit;
		if ($hasMore)
		{
			$rows = array_slice($rows, 0, $limit, true);
		}

		// The rows are keyed by the id of the offer, so the cursor keeps pointing at the last one given
		// out even when the caller asked for an answer without the id in it.
		$lastId = array_key_last($rows);

		return new TailResponse(
			items: $this->getDtoMapper()->mapCollection($rows, $fields),
			hasMore: $hasMore,
			cursorField: SkuCursorStructure::FIELD,
			cursorValue: $lastId === null ? null : (string)$lastId,
		);
	}
}
