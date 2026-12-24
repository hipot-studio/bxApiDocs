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

final class IntegrationRemover
{
	public function __construct(
		private readonly IntegrationRepository $integrationRepository = new IntegrationRepository(),
	)
	{
	}

	/**
	 * @param ComponentAdapterInterface[] $adapters
	 */
	public function removeIntegration(Integration $integration, array $adapters): Result
	{
		$integrationId = (int)$integration->getId();
		$result = (new Result())->setData(['id' => $integrationId]);

		$eventsDisabled = EventController::isEventsDisabled();
		EventController::disableEvents();
		try
		{
			foreach ($adapters as $adapter)
			{
				try
				{
					$adapter->remove($integration);
				}
				catch (IntegrationComponentException $exception)
				{
					$result->addErrors($exception->getErrors());
				}
			}

			if ($result->isSuccess())
			{
				$this->deleteRow($integrationId, $result);
			}
		}
		finally
		{
			$this->restoreEvents($eventsDisabled);
		}

		return $result;
	}

	/**
	 * @param ComponentAdapterInterface[] $adapters
	 */
	public function removeComponents(Integration $integration, array $adapters): Result
	{
		$result = (new Result())->setData(['id' => (int)$integration->getId()]);

		$eventsDisabled = EventController::isEventsDisabled();
		EventController::disableEvents();
		try
		{
			foreach ($adapters as $adapter)
			{
				try
				{
					$adapter->remove($integration);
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

	private function deleteRow(int $integrationId, Result $result): void
	{
		try
		{
			$this->integrationRepository->delete($integrationId);
		}
		catch (PersistenceException $exception)
		{
			$this->handlePersistenceFailure($exception, $result);
		}
	}

	private function saveRow(Integration $integration, Result $result): void
	{
		try
		{
			$this->integrationRepository->save($integration);
		}
		catch (PersistenceException $exception)
		{
			$this->handlePersistenceFailure($exception, $result);
		}
	}

	private function handlePersistenceFailure(PersistenceException $exception, Result $result): void
	{
		if ($exception->getPrevious() !== null)
		{
			throw $exception;
		}

		$result->addErrors($exception->getErrors() ?: [new Error($exception->getMessage())]);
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
