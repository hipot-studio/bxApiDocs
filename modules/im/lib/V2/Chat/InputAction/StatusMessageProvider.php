<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\InputAction;

use Bitrix\Main\Application;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

class StatusMessageProvider
{
	private const EVENT_ON_GET_MESSAGES = 'OnGetInputActionStatusMessages';
	private const MODULE_ID = 'im';
	private const AIASSISTANT_MODULE_ID = 'aiassistant';

	public static function get(Platform $platform = Platform::WEB): array
	{
		$event = new Event(
			self::MODULE_ID,
			self::EVENT_ON_GET_MESSAGES,
			[
				'platform' => $platform->value,
			],
		);
		$event->send();

		return self::resolveMessages($event);
	}

	private static function resolveMessages(Event $event): array
	{
		$messages = self::extractMessagesFromEventResults($event);
		if (self::hasAiAssistantResult($event))
		{
			return $messages;
		}

		if (!Loader::includeModule('aiassistant'))
		{
			return $messages;
		}

		$root = Application::getDocumentRoot() . '/bitrix/modules/aiassistant/lib/Core';
		$legacyMessages = [];
		foreach ([
			$root . '/Enum/AiClientStatusMessage.php',
			$root . '/Service/StopPresentationService.php',
		] as $path)
		{
			if (is_file($path))
			{
				$legacyMessages = [...$legacyMessages, ...Loc::loadLanguageFile($path)];
			}
		}

		return array_merge(self::filterMessages($legacyMessages), $messages);
	}

	private static function hasAiAssistantResult(Event $event): bool
	{
		foreach ($event->getResults() as $eventResult)
		{
			if (
				$eventResult->getType() === EventResult::SUCCESS
				&& $eventResult->getModuleId() === self::AIASSISTANT_MODULE_ID
			)
			{
				return true;
			}
		}

		return false;
	}

	private static function extractMessagesFromEventResults(Event $event): array
	{
		$messages = [];
		foreach ($event->getResults() as $eventResult)
		{
			if ($eventResult->getType() === EventResult::SUCCESS)
			{
				$eventResultMessages = $eventResult->getParameters();
				if (is_array($eventResultMessages))
				{
					$messages[] = self::filterMessages($eventResultMessages);
				}
			}
		}

		return empty($messages) ? [] : array_merge(...$messages);
	}

	private static function filterMessages(array $messages): array
	{
		return array_filter(
			$messages,
			function ($text)
			{
				return is_string($text);
			},
		);
	}
}
