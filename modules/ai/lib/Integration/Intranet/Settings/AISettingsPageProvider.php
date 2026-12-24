<?php

namespace Bitrix\AI\Integration\Intranet\Settings;

use Bitrix\Main\Localization\Loc;
use Bitrix\Intranet;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

/**
 * Class for settings provider
 */
class AISettingsPageProvider implements Intranet\Settings\SettingsExternalPageProviderInterface
{
	protected const SORT = 100;

	public function getType(): string
	{
		return 'ai';
	}

	public function getTitle(): string
	{
		$nameService = new CopilotNameService();
		// the renamed West gets the generic title as the CIS does
		if (
			(method_exists($nameService, 'isAgentRenamed') && $nameService->isAgentRenamed())
			|| (method_exists($nameService, 'isWestRenamed') && $nameService->isWestRenamed())
		)
		{
			return Loc::getMessage('AI_SETTINGS_PAGE_TITLE_AI');
		}

		return Loc::getMessage('AI_SETTINGS_PAGE_TITLE_MSGVER_1', [
			'#COPILOT_NAME#' => $nameService->getCopilotName(),
		]);
	}

	public function getJsExtensions(): array
	{
		return [
			'ai.integration.intranet-settings'
		];
	}

	public function getDataManager(array $data = []): Intranet\Settings\SettingsInterface
	{
		return new AISetting($data);
	}

	public function getSort(): int
	{
		return self::SORT;
	}
}
