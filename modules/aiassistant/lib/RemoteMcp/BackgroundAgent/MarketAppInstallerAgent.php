<?php

namespace Bitrix\AiAssistant\RemoteMcp\BackgroundAgent;

use Bitrix\AiAssistant\Integrations\Rest\Marketplace\MarketAppInstaller;
use Bitrix\Main\DI\ServiceLocator;

final class MarketAppInstallerAgent
{
	public static function run(): string
	{
		ServiceLocator::getInstance()
			->get(MarketAppInstaller::class)
			->installApps()
		;

		return self::getAgentName();
	}

	private static function getAgentName(): string
	{
		return '\\Bitrix\\AiAssistant\\RemoteMcp\\BackgroundAgent\\MarketAppInstallerAgent::run();';
	}
}
