<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings;

use Bitrix\Intranet\Settings\SettingsExternalPageProviderInterface;
use Bitrix\Intranet\Settings\SettingsInterface;
use Bitrix\Main\Localization\Loc;

class McpSettingsPageProvider implements SettingsExternalPageProviderInterface
{
	public function getType(): string
	{
		return McpSetting::TYPE;
	}

	public function getSort(): int
	{
		return 100;
	}

	public function getJsExtensions(): array
	{
		return [
			'aiassistant.integration.intranet-settings'
		];
	}

	public function getTitle(): string
	{
		return Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_MCP_SETTINGS_PAGE_TITLE');
	}

	public function getDataManager(array $data = []): SettingsInterface
	{
		return new McpSetting($data);
	}
}
