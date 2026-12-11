<?php

declare(strict_types=1);

use Bitrix\Crm\EntityPreset;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CrmRequisitePresetFieldsComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		global $APPLICATION;

		$APPLICATION->IncludeComponent('bitrix:crm.config.preset.edit', '', [
			'ENTITY_TYPE_ID' => EntityPreset::Requisite,
			'PRESET_ID' => (int)($this->arParams['PRESET_ID'] ?? 0),
			'AJAX_MODE' => 'Y',
			'AJAX_OPTION_SHADOW' => 'N',
			'AJAX_OPTION_JUMP' => 'N',
			'AJAX_OPTION_HISTORY' => 'N',
		], $this);
	}
}
