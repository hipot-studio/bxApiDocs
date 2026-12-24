<?php

namespace Bitrix\BIConnector\Internal\Integration\AiAssistant\McpConnection;

use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BitrixInternalMcpServerSwitcher;
use Bitrix\Main\Loader;

final class McpConnectionButtonVisibility
{
	public static function isHiddenByServerSetting(): bool
	{
		if (!Loader::includeModule('aiassistant') || !class_exists(BitrixInternalMcpServerSwitcher::class))
		{
			return false;
		}

		return (new BitrixInternalMcpServerSwitcher())->getValue() === false;
	}
}
