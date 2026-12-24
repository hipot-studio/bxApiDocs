<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Integration\Im;

use Bitrix\Im\Bot;
use Bitrix\Im\Model\BotTable;
use Bitrix\Main\Loader;

class ChatBotGateway
{
	private const MODULE_ID = 'rest';

	public function isAvailable(): bool
	{
		return Loader::includeModule('im');
	}

	public function register(ChatBotData $bot): int
	{
		if (!$this->isAvailable())
		{
			return 0;
		}

		return (int)Bot::register($this->toFields($bot));
	}

	public function update(int $botId, ChatBotData $bot): bool
	{
		if ($botId <= 0 || !$this->isAvailable())
		{
			return false;
		}

		return Bot::update(['BOT_ID' => $botId], $this->toFields($bot)) === true;
	}

	public function exists(int $botId): bool
	{
		return $this->findBot($botId) !== null;
	}

	public function getAppId(int $botId): ?string
	{
		$bot = $this->findBot($botId);

		return $bot === null ? null : (string)$bot['APP_ID'];
	}

	public function unRegister(int $botId): void
	{
		if ($botId <= 0 || !$this->isAvailable())
		{
			return;
		}

		Bot::unRegister([
			'BOT_ID' => $botId,
			'MODULE_ID' => self::MODULE_ID,
		]);
	}

	private function toFields(ChatBotData $bot): array
	{
		$fields = [
			'TYPE' => $bot->type,
			'EVENT_MESSAGE_ADD' => $bot->handlerUrl,
			'EVENT_WELCOME_MESSAGE' => $bot->handlerUrl,
			'EVENT_BOT_DELETE' => $bot->handlerUrl,
			'MODULE_ID' => self::MODULE_ID,
			'PROPERTIES' => [
				'NAME' => $bot->name,
			],
			'APP_ID' => $bot->appId,
		];
		if ($bot->code !== null)
		{
			$fields['CODE'] = $bot->code;
		}

		if ($bot->messageChangeHandlerUrl !== null)
		{
			$fields['EVENT_MESSAGE_UPDATE'] = $bot->messageChangeHandlerUrl;
			$fields['EVENT_MESSAGE_DELETE'] = $bot->messageChangeHandlerUrl;
		}

		return $fields;
	}

	private function findBot(int $botId): ?array
	{
		if ($botId <= 0 || !$this->isAvailable())
		{
			return null;
		}

		$bot = BotTable::getList([
			'filter' => ['=BOT_ID' => $botId],
			'select' => ['BOT_ID', 'APP_ID'],
			'limit' => 1,
		])->fetch();

		return $bot ?: null;
	}
}
