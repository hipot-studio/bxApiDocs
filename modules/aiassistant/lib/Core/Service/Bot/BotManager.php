<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Service\Bot;

use Bitrix\AiAssistant\Core\Im\ImBot;
use Bitrix\AiAssistant\Facade\User;
use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;

class BotManager
{
	public function __construct()
	{
		if (!Loader::includeModule('im') || !Loader::includeModule('imbot'))
		{
			throw new SystemException('can not include module "im"');
		}
	}

	public function isAvailable(): bool
	{
		return (bool)$this->getBotId();
	}

	public function register(array $params = []): ?int
	{
		return ImBot::register($params);
	}

	public function unregister(): bool
	{
		return ImBot::unRegister();
	}

	/**
	 * The bot the portal answers with as its assistant, for im and other modules. Code of this module
	 * works with Marta herself through getMartaBotId().
	 */
	public function getBotId(): int
	{
		return ImBot::getAssistantBotId();
	}

	public function getMartaBotId(): int
	{
		return ImBot::getBotId();
	}

	public function getValidatedBotId(): int
	{
		return ImBot::getValidatedBotId();
	}

	public function isRegistered(): bool
	{
		return ImBot::isRegistered();
	}

	public function getBotAvatar(): string
	{
		$botId = $this->getMartaBotId();
		if ($botId <= 0)
		{
			return ImBot::getAvatarUri();
		}

		$photoSrc = User::getResizedPhotoSrc($botId, 240, 240);

		return $photoSrc ?? ImBot::getAvatarUri();
	}

	public function onAfterUserUpdate(array $fields): void
	{
		$botId = ImBot::getBotId();
		$changedId = (int)($fields['ID'] ?? 0);

		if ($botId > 0 && $changedId === $botId && array_key_exists('PERSONAL_PHOTO', $fields))
		{
			User::clearResizedPhotoCache($botId, 240, 240);
		}
	}
}
