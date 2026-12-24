<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * Building a document product row out of a product.
 *
 * The row is what the answer describes, and it does not exist yet, so the product is a parameter of the
 * call rather than the id of the resource. The document is optional on purpose: a row is added to a
 * document that has not been saved yet just as often as to a saved one.
 */
class LoadProductModelRequest extends Request
{
	/** Id of the variation, not of the parent product. */
	public int $productId;

	public ?int $documentId = null;

	public ?string $documentType = null;

	public ?SelectStructure $select = null;
}
