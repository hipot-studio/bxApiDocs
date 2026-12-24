<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Tax block of a document product row.
 *
 * It carries no currency of its own, so a change of the document currency leaves it as it is.
 */
class VatDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_PRICE_WITH_VAT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_PRICE_WITH_VAT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $priceWithVat;

	/** Fraction, not percent: 0.2 stands for 20%. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_RATE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_RATE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?float $vatRate;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_INCLUDED_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_INCLUDED_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $vatIncluded;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_VALUE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_VAT_VALUE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $vatValue;
}
