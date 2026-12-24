<?php

namespace Bitrix\AiAssistant\Integrations\Main\EventHandler;

use Bitrix\AiAssistant\Core\Service\Bot\BotManager;
use Bitrix\Main\DI\ServiceLocator;

final class UserEventHandler
{
	public static function onAfterUserUpdate($fields): void
	{
		$botManager = ServiceLocator::getInstance()->get(BotManager::class);
		$botManager->onAfterUserUpdate($fields);
	}
}