<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Service\Integration\Component;

use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\APAuth\PasswordTable;
use Bitrix\Rest\APAuth\PermissionTable;
use Bitrix\Rest\Internal\Entity\IncomingWebhook\IncomingWebhook;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationComponentException;
use Bitrix\Rest\Internal\Repository\IncomingWebhookRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;

class IncomingWebhookSaver
{
	public function __construct(
		private readonly IncomingWebhookRepository $repository = new IncomingWebhookRepository(),
	)
	{
	}

	public function save(?int $passwordId, int $userId, string $title, array $scope): int
	{
		$scope = PermissionTable::cleanPermissionList($scope);

		if ((int)$passwordId > 0)
		{
			$webhook = $this->repository->getById($passwordId);
			if ($webhook !== null)
			{
				$this->updatePassword($webhook, $title, $scope);

				return $passwordId;
			}
		}

		return $this->createPassword($userId, $title, $scope);
	}

	private function updatePassword(IncomingWebhook $webhook, string $title, array $scope): void
	{
		$passwordId = (int)$webhook->getId();

		try
		{
			if ($title !== '' && $webhook->getTitle() !== $title)
			{
				$this->repository->updateTitle($passwordId, $title);
			}
			$this->repository->replaceScopes($webhook, $scope);
		}
		catch (PersistenceException $exception)
		{
			$this->throwSaveError($exception);
		}
	}

	private function createPassword(int $userId, string $title, array $scope): int
	{
		$webhook = new IncomingWebhook(
			userId: $userId,
			password: PasswordTable::generatePassword(),
			title: (string)Loc::getMessage('REST_APP_SYSCOMMENT', ['#TITLE#' => $title]),
			comment: (string)Loc::getMessage('REST_APP_COMMENT'),
			dateCreate: new DateTime(),
		);

		try
		{
			$this->repository->save($webhook);
			$this->repository->replaceScopes($webhook, $scope);
		}
		catch (PersistenceException $exception)
		{
			$this->throwSaveError($exception);
		}

		return (int)$webhook->getId();
	}

	private function throwSaveError(PersistenceException $exception): never
	{
		$previous = $exception->getPrevious();
		if ($previous !== null)
		{
			throw $previous;
		}

		throw new IntegrationComponentException([new IntegrationError(IntegrationError::INCOMING_WEBHOOK_SAVE_ERROR)]);
	}
}
