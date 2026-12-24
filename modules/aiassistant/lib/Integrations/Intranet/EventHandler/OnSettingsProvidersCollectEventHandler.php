<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\EventHandler;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\McpSetting;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\McpSettingsPageProvider;
use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;

/**
 * Not final: the region is an environment fact and the box/cloud matrix has to be assertable.
 */
class OnSettingsProvidersCollectEventHandler
{
	protected static function getRegion(): string
	{
		return (string)(Application::getInstance()->getLicense()->getRegion() ?? 'ru');
	}

	public static function handle(Event $event): void
	{
		$feature = Feature::getInstance();

		// On a box the cloud MCP options stay off, but the settings page is the only way to
		// switch the local MCP server on - including the regions where the cloud feature is not
		// offered: the regional restriction of the cloud does not travel to a box.
		if (!$feature->isBoxMcpServerAvailable())
		{
			$zone = static::getRegion();
			if (in_array($zone, ['cn'], true))
			{
				return;
			}

			// The page is registered while it has at least one group to show. Where remote MCP does
			// not exist as a feature its group is gone, and the page stays only for the internal
			// Bitrix MCP.
			if (!McpSetting::hasAvailableGroups())
			{
				return;
			}
		}

		$providers = $event->getParameter('providers');

		$provider = new McpSettingsPageProvider();
		$providers[$provider->getType()] = $provider;

		$event->addResult(
			new EventResult(
				EventResult::SUCCESS,
				['providers' => $providers],
			)
		);
	}
}
