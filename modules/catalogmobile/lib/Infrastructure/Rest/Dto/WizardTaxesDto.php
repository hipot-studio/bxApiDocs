<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Tax settings of the portal the wizard fills its tax step with.
 */
class WizardTaxesDto extends Dto
{
	/** Whether the portal counts taxes at all: with taxes off the step keeps the rate out of sight. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_IS_TAX_MODE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_IS_TAX_MODE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $isTaxMode;

	#[ElementType(VatRateDto::class)]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_VAT_RATES_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_VAT_RATES_DESCRIPTION', phraseSrcFile: __FILE__))]
	public DtoCollection $vatRates;

	/** Whether the price of a new product is meant to include the tax. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_VAT_INCLUDED_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_VAT_INCLUDED_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $vatIncluded;

	/** Rate preselected by the wizard. Zero when the portal has no default rate. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_DEFAULT_VAT_ID_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_TAXES_DEFAULT_VAT_ID_DESCRIPTION', phraseSrcFile: __FILE__))]
	public int $defaultVatId;
}
