<?php

namespace Bitrix\AiAssistant\Integrations\AI;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\EventResult;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

/**
 * Handler for `ai:onTuningLoad` — registers the "Web search" tuning group.
 *
 * @see \Bitrix\AI\Tuning\Manager::loadExternal
 */
class WebSearchSettings
{
	public const GROUP_CODE = 'web_search';
	public const ITEM_CHAT = 'web_search_chat';

	public const DEFAULT_ENABLED = true;

	public static function onTuningLoad(): EventResult
	{
		if (!Feature::getInstance()->isWebSearchEnabled())
		{
			return new EventResult();
		}

		$result = new EventResult();

		if (!Feature::getInstance()->isBitrixGptV2Available('copilot_force_search_available', 'im'))
		{
			return $result;
		}

		$copilotName = (new CopilotNameService())->getCopilotName();
		$result->modifyFields([
			'groups' => [
				self::GROUP_CODE => [
					'title' => Loc::getMessage('AIASSISTANT_AI_WEB_SEARCH_GROUP_TITLE'),
					'description' => Loc::getMessage('AIASSISTANT_AI_WEB_SEARCH_GROUP_DESCRIPTION', [
						'#COPILOT_NAME#' => $copilotName,
					]),
					'icon' => [
						'code' => '--search-1',
					],
					'sort' => 100,
				],
			],
			'items' => [
				self::ITEM_CHAT => [
					'group' => self::GROUP_CODE,
					'title' => Loc::getMessage('AIASSISTANT_AI_WEB_SEARCH_CHAT_TITLE'),
					'header' => Loc::getMessage('AIASSISTANT_AI_WEB_SEARCH_CHAT_HEADER', [
						'#COPILOT_NAME#' => $copilotName,
					]),
					'type' => \Bitrix\AI\Tuning\Type::BOOLEAN,
					'default' => self::DEFAULT_ENABLED,
					'sort' => 1,
				],
			],
		]);

		return $result;
	}
}
