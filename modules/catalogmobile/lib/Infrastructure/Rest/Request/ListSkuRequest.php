<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\CatalogMobile\Infrastructure\Rest\Structure\SkuCursorStructure;
use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Listing the trade offers of a product.
 *
 * The product is named by any of its variations, because that is what the caller holds: the product
 * card knows the offer the user picked, not the product behind it.
 */
class ListSkuRequest extends Request
{
	/** Id of the variation, not of the parent product. */
	public int $variationId;

	/**
	 * Where the previous page stopped, in the shape that page gave back: {field: 'id', value}.
	 * Absent means the listing starts from the first offer.
	 */
	public ?SkuCursorStructure $cursor = null;

	/**
	 * Fields of the offer to answer with. Absent means all of them, unless the token of the caller
	 * grants a narrower set: the platform then puts that set here, and the answer holds nothing else.
	 */
	public ?SelectStructure $select = null;
}
