<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto;

use Bitrix\Main\Localization\LocalizableMessage;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * Inventory settings of the portal: they decide whether the wizard asks for a quantity at all.
 */
class InventoryControlDto extends Dto
{
	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_INVENTORY_CONTROL_IS_INVENTORY_CONTROL_ENABLED_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_INVENTORY_CONTROL_IS_INVENTORY_CONTROL_ENABLED_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $isInventoryControlEnabled;

	#[Title(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_INVENTORY_CONTROL_IS_QUANTITY_CONTROL_ENABLED_TITLE', phraseSrcFile: __FILE__))]
	#[Description(new LocalizableMessage(code: 'CATALOGMOBILE_REST_DTO_INVENTORY_CONTROL_IS_QUANTITY_CONTROL_ENABLED_DESCRIPTION', phraseSrcFile: __FILE__))]
	public bool $isQuantityControlEnabled;
}
