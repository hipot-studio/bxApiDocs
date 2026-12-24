<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Integration\Im\ChatBotGateway;
use Bitrix\Rest\Internal\Repository\IntegrationEventRepository;

class ChatBotRemover
{
	public function __construct(
		private readonly ChatBotGateway $gateway = new ChatBotGateway(),
		private readonly IntegrationEventRepository $eventRepository = new IntegrationEventRepository(),
	)
	{
	}

	public function remove(int $integrationId, ?int $botId): void
	{
		$errors = [];
		$botId = (int)$botId;
		$appId = $this->gateway->getAppId($botId);
		if ($appId !== null)
		{
			$this->gateway->unRegister($botId);
		}

		$events = [
			...$this->eventRepository->getBotEvents($integrationId),
			...$this->eventRepository->getLegacyBotEvents((string)$appId),
		];
		foreach ($events as $event)
		{
			try
			{
				$this->eventRepository->delete((int)$event->getId());
			}
			catch (PersistenceException $exception)
			{
				$previous = $exception->getPrevious();
				if ($previous !== null)
				{
					throw $previous;
				}

				$errors = array_merge($errors, $exception->getErrors() ?: [new Error($exception->getMessage())]);
			}
		}

		if ($errors !== [])
		{
			throw new IntegrationComponentException($errors);
		}
	}
}
