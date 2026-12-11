<?php

declare(strict_types=1);

use Bitrix\Crm\EntityPreset;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CrmRequisitePresetUnusedFieldsComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		global $APPLICATION;

		$APPLICATION->IncludeComponent('bitrix:crm.config.preset.ufields', '', [
			'ENTITY_TYPE_ID' => EntityPreset::Requisite,
		], $this);
	}
}
