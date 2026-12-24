<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Internal\Entity\Event;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\IntegrationEventRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;

class OutgoingEventsSaver
{
	public function __construct(
		private readonly IntegrationEventRepository $eventRepository = new IntegrationEventRepository(),
	)
	{
	}

	public function save(
		int $integrationId,
		int $userId,
		string $title,
		string $applicationToken,
		string $handlerUrl,
		array $events,
	): void
	{
		$errors = [];
		$handlerUrl = trim($handlerUrl);

		if ($handlerUrl === '')
		{
			$errors[] = new IntegrationError(IntegrationError::HANDLER_URL_EMPTY);
		}

		if ($events === [])
		{
			$errors[] = new IntegrationError(IntegrationError::EVENT_LIST_EMPTY);
		}

		if ($errors !== [])
		{
			throw new IntegrationComponentException($errors);
		}

		try
		{
			$this->syncEvents($integrationId, $userId, $title, $applicationToken, $handlerUrl, $events);
		}
		catch (PersistenceException $exception)
		{
			$previous = $exception->getPrevious();
			if ($previous !== null)
			{
				throw $previous;
			}

			throw new IntegrationComponentException([new Error($exception->getMessage())]);
		}
	}

	private function syncEvents(
		int $integrationId,
		int $userId,
		string $title,
		string $applicationToken,
		string $handlerUrl,
		array $eventNames,
	): void
	{
		$storedEvents = [];
		foreach ($this->eventRepository->getOutgoingEvents($integrationId) as $event)
		{
			$storedEvents[$event->getName()] = $event;
		}

		$keptEvents = [];
		$addedEvents = [];
		foreach ($eventNames as $eventName)
		{
			$eventName = (string)$eventName;
			if (isset($storedEvents[$eventName]))
			{
				$keptEvents[] = $storedEvents[$eventName];
				unset($storedEvents[$eventName]);
			}
			else
			{
				$addedEvents[] = new Event(
					id: null,
					appId: null,
					name: $eventName,
					handler: $handlerUrl,
					userId: $userId,
					title: $title,
					comment: null,
					applicationToken: $applicationToken,
					connectorId: null,
					integrationId: $integrationId,
					options: null,
					version: null,
					jsonOptions: null,
				);
			}
		}

		foreach ($storedEvents as $event)
		{
			$this->eventRepository->delete((int)$event->getId());
		}

		foreach ($addedEvents as $event)
		{
			$this->eventRepository->save($event);
		}

		foreach ($keptEvents as $event)
		{
			$event
				->setTitle($title)
				->setHandler($handlerUrl)
				->setUserId($userId)
				->setApplicationToken($applicationToken)
			;
			$this->eventRepository->save($event);
		}
	}
}
