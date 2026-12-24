<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * Searching for a product by a barcode.
 *
 * The barcode goes to the search the way the scanner read it. An empty barcode is a legitimate input:
 * a record of the catalog may carry one.
 */
class GetProductByBarcodeRequest extends Request
{
	public string $barcode;
}
