<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\OnSave;
use Bitrix\AI\Tuning\Type;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

final class BitrixInternalMcpServerSwitcher extends Item
{
	public const OPTION_NAME = 'enable_bitrix_internal_mcp_server';

	public function __construct()
	{
		$optionName = self::OPTION_NAME;

		parent::__construct(
			$optionName,
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_ITEMS_BITRIX_INTERNAL_SERVER_TITLE'),
			Type::BOOLEAN,
			null,
		);

		$this->setValue(
			Option::get('aiassistant', $optionName) === 'Y'
		);

		$onSave = new OnSave(
			fn() => Option::set(
				'aiassistant',
				$optionName,
				$this->getValue() ? 'Y' : 'N',
			),
		);
		$this->setOnSave($onSave);
	}
}
