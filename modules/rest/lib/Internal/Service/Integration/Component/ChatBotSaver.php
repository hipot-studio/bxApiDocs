<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Security\Random;
use Bitrix\Rest\Event\Sender;
use Bitrix\Rest\Internal\Entity\Event;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Integration\Im\ChatBotData;
use Bitrix\Rest\Internal\Integration\Im\ChatBotGateway;
use Bitrix\Rest\Internal\Repository\IntegrationEventRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;

class ChatBotSaver
{
	private const IM_MODULE_ID = 'im';
	private const APP_ID_PREFIX = 'custom';
	private const CLIENT_ID_LENGTH = 32;
	private const CODE_LENGTH = 16;
	private const BASE_EVENTS = ['onImBotMessageAdd', 'onImBotJoinChat', 'onImBotDelete'];
	private const MESSAGE_CHANGE_EVENTS = ['onImBotMessageUpdate', 'onImBotMessageDelete'];
	private const BOT_TYPE_SUPERVISOR = 'S';
	private const BOT_TYPE_OPENLINE = 'O';
	private const MESSAGE_CHANGE_BOT_TYPES = [self::BOT_TYPE_SUPERVISOR, self::BOT_TYPE_OPENLINE];

	public function __construct(
		private readonly ChatBotGateway $gateway = new ChatBotGateway(),
		private readonly IntegrationEventRepository $eventRepository = new IntegrationEventRepository(),
	)
	{
	}

	public function save(int $integrationId, ?int $botId, string $name, string $type, string $handlerUrl): ?int
	{
		if (!$this->gateway->isAvailable())
		{
			return null;
		}

		$handlerUrl = trim($handlerUrl);
		if ($name === '' || $handlerUrl === '')
		{
			throw new IntegrationComponentException([
				new IntegrationError(IntegrationError::BOT_REQUIRED_FIELD_EMPTY),
			]);
		}

		$storedBotId = (int)$botId;
		$appId = $storedBotId > 0 ? $this->gateway->getAppId($storedBotId) : null;
		$isBotExisting = $appId !== null;

		$code = null;
		if ($appId === null || $appId === '')
		{
			$clientId = Random::getString(self::CLIENT_ID_LENGTH);
			$appId = self::APP_ID_PREFIX . $clientId;
			$code = Random::getString(self::CODE_LENGTH);
		}
		else
		{
			$clientId = $this->getClientId($appId);
		}

		$messageChangeHandlerUrl = null;
		if (in_array($type, self::MESSAGE_CHANGE_BOT_TYPES, true))
		{
			$messageChangeHandlerUrl = $this->getEventHandler($handlerUrl, $clientId);
		}

		$bot = new ChatBotData(
			type: $type,
			name: $name,
			appId: $appId,
			handlerUrl: $handlerUrl,
			messageChangeHandlerUrl: $messageChangeHandlerUrl,
			code: $code,
		);

		$savedBotId = $this->saveBot($isBotExisting ? $storedBotId : 0, $bot);
		if ($savedBotId <= 0)
		{
			throw new IntegrationComponentException([
				new IntegrationError(IntegrationError::BOT_CREATE),
			]);
		}

		$this->syncBotEvents($integrationId, $savedBotId, $appId, $clientId, $type, $handlerUrl);

		return $savedBotId;
	}

	private function syncBotEvents(
		int $integrationId,
		int $botId,
		string $appId,
		string $clientId,
		string $type,
		string $handlerUrl,
	): void
	{
		$eventHandler = $this->getEventHandler($handlerUrl, $clientId);
		$eventNames = self::BASE_EVENTS;
		if (in_array($type, self::MESSAGE_CHANGE_BOT_TYPES, true))
		{
			$eventNames = [...$eventNames, ...self::MESSAGE_CHANGE_EVENTS];
		}

		try
		{
			$this->syncEvents($integrationId, $eventNames, $eventHandler, $clientId, $appId);
		}
		catch (PersistenceException $exception)
		{
			$previous = $exception->getPrevious();
			if ($previous !== null)
			{
				throw $previous;
			}

			throw new IntegrationComponentException(
				$exception->getErrors() ?: [new Error($exception->getMessage())],
				$botId,
			);
		}
	}

	private function saveBot(int $botId, ChatBotData $bot): int
	{
		if ($botId > 0)
		{
			return $this->gateway->update($botId, $bot) ? $botId : 0;
		}

		return $this->gateway->register($bot);
	}

	private function getClientId(string $appId): string
	{
		if (mb_stripos($appId, self::APP_ID_PREFIX) === 0)
		{
			return mb_substr($appId, mb_strlen(self::APP_ID_PREFIX));
		}

		return $appId;
	}

	private function getEventHandler(string $handlerUrl, string $clientId): string
	{
		return $handlerUrl . (str_contains($handlerUrl, '?') ? '&' : '?') . 'CLIENT_ID=' . $clientId;
	}

	private function syncEvents(
		int $integrationId,
		array $eventNames,
		string $eventHandler,
		string $clientId,
		string $appId,
	): void
	{
		$botEventNames = array_combine(
			array_map('mb_strtoupper', [...self::BASE_EVENTS, ...self::MESSAGE_CHANGE_EVENTS]),
			[...self::BASE_EVENTS, ...self::MESSAGE_CHANGE_EVENTS],
		);
		$missingEventNames = array_combine($eventNames, $eventNames);

		$events = [
			...$this->eventRepository->getBotEvents($integrationId),
			...$this->eventRepository->getLegacyBotEvents($appId),
		];
		foreach ($events as $event)
		{
			$eventName = $botEventNames[mb_strtoupper($event->getName())] ?? null;
			if ($eventName === null)
			{
				continue;
			}

			if (
				isset($missingEventNames[$eventName])
				&& $event->getHandler() === $eventHandler
				&& $event->getApplicationToken() === $clientId
			)
			{
				unset($missingEventNames[$eventName]);
				if ($event->getIntegrationId() !== $integrationId)
				{
					$this->eventRepository->save($event->setIntegrationId($integrationId));
				}

				continue;
			}

			$this->eventRepository->delete((int)$event->getId());
		}

		foreach ($missingEventNames as $eventName)
		{
			$this->eventRepository->save($this->createEvent($integrationId, $eventName, $eventHandler, $clientId));
			Sender::bind(self::IM_MODULE_ID, $eventName);
		}
	}

	private function createEvent(int $integrationId, string $eventName, string $eventHandler, string $clientId): Event
	{
		return new Event(
			id: null,
			appId: 0,
			name: mb_strtoupper($eventName),
			handler: $eventHandler,
			userId: 0,
			title: null,
			comment: null,
			applicationToken: $clientId,
			connectorId: null,
			integrationId: $integrationId,
			options: null,
			version: null,
			jsonOptions: null,
		);
	}
}
