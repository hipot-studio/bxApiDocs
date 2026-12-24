<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * A sum with the currency it is expressed in.
 *
 * The sum is always a number: the old layer turned a converted price into a string with two decimals
 * and left an unconverted one a number, so the type of the field depended on whether the currency changed.
 */
class MoneyDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MONEY_AMOUNT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MONEY_AMOUNT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $amount;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MONEY_CURRENCY_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_MONEY_CURRENCY_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $currency;
}
