<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Rest\Engine\Access\HoldEntity;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\IncomingWebhookRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;

class IncomingWebhookRemover
{
	public function __construct(
		private readonly IncomingWebhookRepository $repository = new IncomingWebhookRepository(),
	)
	{
	}

	public function remove(int $passwordId): void
	{
		if ($passwordId <= 0)
		{
			return;
		}

		try
		{
			$this->repository->deleteScopes($passwordId);
			$webhook = $this->repository->getById($passwordId);
			if ($webhook === null)
			{
				return;
			}

			$this->repository->delete($passwordId);
		}
		catch (PersistenceException $exception)
		{
			$previous = $exception->getPrevious();
			if ($previous !== null)
			{
				throw $previous;
			}

			throw new IntegrationComponentException([new IntegrationError(IntegrationError::DELETE_WEBHOOK)]);
		}

		$password = $webhook->getPassword();
		if (HoldEntity::is(HoldEntity::TYPE_WEBHOOK, $password))
		{
			HoldEntity::delete(HoldEntity::TYPE_WEBHOOK, $password);
			HoldEntity::checkBlockCode(HoldEntity::TYPE_WEBHOOK);
		}
	}
}
