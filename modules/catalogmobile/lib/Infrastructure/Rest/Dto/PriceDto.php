<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Prices of a document product row. Both sums are expressed in the currency of the document.
 */
class PriceDto extends Dto
{
	/** Empty when the caller has no permission to see purchase information. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_PURCHASE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_PURCHASE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?MoneyDto $purchase;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_SELL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_SELL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?MoneyDto $sell;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_VAT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_PRICE_VAT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?VatDto $vat;
}
