<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Rights the steps of the wizard consult to tell an editable field from a read-only one.
 *
 * Only the rights the wizard itself acts upon are here. The old layer answered with the whole permission
 * block of the mobile module, matrix of the document types included, and none of it took part in a step.
 */
class WizardPermissionsDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_ADD_PRODUCT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_ADD_PRODUCT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $canAddProduct;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_EDIT_PRODUCT_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_EDIT_PRODUCT_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $canEditProduct;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_EDIT_PRICE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_EDIT_PRICE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $canEditPrice;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_VIEW_PURCHASE_PRICE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_VIEW_PURCHASE_PRICE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $canViewPurchasePrice;

	/** Whether a store may be created right from the step that asks for the quantity. */
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_MODIFY_STORE_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_WIZARD_PERMISSIONS_CAN_MODIFY_STORE_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $canModifyStore;
}
