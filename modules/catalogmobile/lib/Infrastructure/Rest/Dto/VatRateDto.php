<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Tax rate of the portal, an item the wizard lets the user pick from.
 */
class VatRateDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $id;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_NAME_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_NAME_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?string $name;

	/** Percent, not fraction: 20 stands for 20%. A rate that excludes tax comes out as zero. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_RATE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_VAT_RATE_RATE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public float $rate;
}
