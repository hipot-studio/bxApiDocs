<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Answer of the search for a product by a barcode.
 *
 * A barcode nothing was found by is not an error: the id comes back empty, and the caller shows
 * "product not found" by it. The scanner depends on that.
 */
class ProductBarcodeDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_BARCODE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRODUCT_BARCODE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?int $id;
}
