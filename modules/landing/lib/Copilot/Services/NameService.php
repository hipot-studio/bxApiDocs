<?php
declare(strict_types=1);

namespace Bitrix\Landing\Copilot\Services;

use Bitrix\AI\Services\CopilotNameService;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot;

/**
 * Service for retrieving and processing the Copilot assistant's name.
 */
class NameService
{
	/**
	 * Retrieves the configured name of the Copilot assistant.
	 *
	 * @param bool $useAgentName Whether to use the agent display name.
	 * @return string|null The name of the Copilot assistant if available, or null if the AI module is not loaded.
	 */
	public static function getCopilotName(bool $useAgentName = false): ?string
	{
		if (!Loader::includeModule('ai'))
		{
			return null;
		}

		if (
			$useAgentName
			&& Loader::includeModule('ui')
			&& method_exists(Copilot\CopilotNameService::class, 'getAgentShortName')
		)
		{
			return (new Copilot\CopilotNameService())->getAgentShortName();
		}

		return (new CopilotNameService())->getCopilotName();
	}

	public static function isAgentRenamed(): bool
	{
		return Loader::includeModule('ai')
			&& Loader::includeModule('ui')
			&& method_exists(Copilot\CopilotNameService::class, 'isAgentRenamed')
			&& (new Copilot\CopilotNameService())->isAgentRenamed()
		;
	}

	/**
	 * Replaces the placeholder #COPILOT_NAME# in a given phrase with the actual Copilot name.
	 *
	 * @param string|null $phrase The input text containing the #COPILOT_NAME# placeholder.
	 * @param bool $useAgentName Whether to use the agent display name.
	 *
	 * @return string The processed string with the placeholder replaced by the Copilot name or an empty string.
	 */
	public static function replaceCopilotName(?string $phrase, bool $useAgentName = false): string
	{
		if (!is_string($phrase))
		{
			return '';
		}

		$copilotName = self::getCopilotName($useAgentName);

		if (!is_string($copilotName))
		{
			return $phrase;
		}

		return str_replace("#COPILOT_NAME#", $copilotName, $phrase);
	}
}
