<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * Dictionaries the product wizard fills its steps with.
 *
 * The mode of the wizard chooses the blocks: a dictionary another mode is answered with is left out of
 * the answer instead of arriving empty, so that "the mode has no stores" cannot be read as "the user is
 * allowed no store". Permissions come in both modes.
 */
class WizardConfigDto extends Dto
{
	#[ElementType(StoreDto::class)]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_STORES_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_STORES_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?DtoCollection $stores;

	#[ElementType(MeasureDto::class)]
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_MEASURES_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_MEASURES_DESCRIPTION', phraseSrcFile: __FILE__))]
	public DtoCollection $measures;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_TAXES_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_TAXES_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?WizardTaxesDto $taxes;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_INVENTORY_CONTROL_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_INVENTORY_CONTROL_DESCRIPTION', phraseSrcFile: __FILE__))]
	public ?InventoryControlDto $inventoryControl;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_PERMISSIONS_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_CONFIG_PERMISSIONS_DESCRIPTION', phraseSrcFile: __FILE__))]
	public WizardPermissionsDto $permissions;
}
