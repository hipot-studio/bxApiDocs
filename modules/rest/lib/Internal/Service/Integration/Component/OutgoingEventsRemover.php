<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\IntegrationEventRepository;

class OutgoingEventsRemover
{
	public function __construct(
		private readonly IntegrationEventRepository $eventRepository = new IntegrationEventRepository(),
	)
	{
	}

	public function remove(int $integrationId): void
	{
		try
		{
			foreach ($this->eventRepository->getOutgoingEvents($integrationId) as $event)
			{
				$this->eventRepository->delete((int)$event->getId());
			}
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
}
