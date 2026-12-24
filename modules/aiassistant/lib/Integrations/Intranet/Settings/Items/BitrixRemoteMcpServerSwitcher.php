<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\OnSave;
use Bitrix\AI\Tuning\Type;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class BitrixRemoteMcpServerSwitcher extends Item
{
	public function __construct()
	{
		$optionName = RemoteMcpFeature::ACTIVE_OPTION_NAME;

		$titleCode = 'AI_INTEGRATION_INTRANET_SETTINGS_ITEMS_BITRIX_REMOTE_SERVER_TITLE';
		$titleReplacements = [];
		if (Feature::getInstance()->isBitrixGptV2Available())
		{
			$titleCode .= '_BITRIX_GPT';
			$titleReplacements['#COPILOT_NAME#'] = (new CopilotNameService())->getCopilotName();
		}

		parent::__construct(
			$optionName,
			Loc::getMessage($titleCode, $titleReplacements),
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
