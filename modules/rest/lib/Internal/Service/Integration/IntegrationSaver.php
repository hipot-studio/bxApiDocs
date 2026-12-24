<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration;

use Bitrix\Main\Error;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;
use Bitrix\Rest\Internal\Service\Integration\Adapter\ComponentAdapterInterface;
use Bitrix\Rest\Preset\EventController;

final class IntegrationSaver
{
	public function __construct(
		private readonly IntegrationRepository $integrationRepository = new IntegrationRepository(),
	)
	{
	}

	/**
	 * @param ComponentAdapterInterface[] $adapters
	 */
	public function save(Integration $integration, array $adapters): Result
	{
		$result = new Result();
		if ((int)$integration->getId() > 0)
		{
			$result->setData(['id' => (int)$integration->getId()]);
		}

		foreach ($adapters as $adapter)
		{
			try
			{
				$adapter->prepare();
			}
			catch (IntegrationComponentException $exception)
			{
				return $result->addErrors($exception->getErrors());
			}
		}

		$eventsDisabled = EventController::isEventsDisabled();
		EventController::disableEvents();
		try
		{
			if ((int)$integration->getId() <= 0)
			{
				if (!$this->saveRow($integration, $result))
				{
					return $result;
				}

				$result->setData(['id' => (int)$integration->getId()]);
			}

			foreach ($adapters as $adapter)
			{
				try
				{
					$adapter->save($integration);
				}
				catch (IntegrationComponentException $exception)
				{
					$result->addErrors($exception->getErrors());
				}
			}

			$this->saveRow($integration, $result);
		}
		finally
		{
			$this->restoreEvents($eventsDisabled);
			Access::getActiveEntity(true);
		}

		return $result;
	}

	private function saveRow(Integration $integration, Result $result): bool
	{
		try
		{
			$this->integrationRepository->save($integration);
		}
		catch (PersistenceException $exception)
		{
			if ($exception->getPrevious() !== null)
			{
				throw $exception;
			}

			$result->addErrors($exception->getErrors() ?: [new Error($exception->getMessage())]);

			return false;
		}

		return true;
	}

	private function restoreEvents(bool $eventsDisabled): void
	{
		if ($eventsDisabled)
		{
			EventController::disableEvents();
		}
		else
		{
			EventController::enableEvents();
		}
	}
}
