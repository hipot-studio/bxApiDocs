<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsEntrySource;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsPresetCatalog;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsScenarioAvailability;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\AiAgentsSection;
use Bitrix\BIConnector\Internal\Integration\AiAssistant\McpConnection\McpConnectionButtonVisibility;
use Bitrix\BIConnector\Internal\Integration\Vibecodeconnector\CoworkEntry;
use Bitrix\Iblock\Component\Tools;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class BIConnectorAiAgentsComponent extends CBitrixComponent
{
	public function executeComponent(): void
	{
		if (!Loader::includeModule('biconnector') || !AiAgentsSection::isAvailable())
		{
			Tools::process404('', true, true, true);

			return;
		}

		global $APPLICATION;
		$APPLICATION->SetTitle(Loc::getMessage('BICONNECTOR_AI_AGENTS_TITLE'));

		// ui.sidepanel.wrapper passes a boolean flag to the component it opens.
		$this->arResult['IS_SLIDER'] = ($this->arParams['IFRAME'] ?? false) === true;

		$this->arResult['ENTRY_SOURCE'] = AiAgentsEntrySource::normalize($this->request->getQuery('from'));
		$this->arResult['COWORK'] = (new CoworkEntry())->resolve((int)CurrentUser::get()->getId());
		// What the section offers is decided here once, the way the launch decides what it accepts.
		$agents = AiAgentsPresetCatalog::getAgents($this->arResult['COWORK']['state'] !== CoworkEntry::STATE_MISSING);
		$this->arResult['AGENTS'] = $agents;
		$this->arResult['PRESETS'] = AiAgentsPresetCatalog::getPresets($agents);
		$this->arResult['CHAT_CARD_IDS'] = array_column(AiAgentsPresetCatalog::getChatCards(), 'id');
		$this->arResult['SCENARIO_AVAILABILITY'] = AiAgentsScenarioAvailability::check();
		$this->arResult['AGENT_CONNECTION_HIDDEN_BY_SERVER_SETTING'] =
			McpConnectionButtonVisibility::isHiddenByServerSetting()
		;

		$this->includeComponentTemplate();
	}
}
