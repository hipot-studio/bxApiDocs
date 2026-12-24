<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\Internal\Access\Preset\IntegrationAccessGuard;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Internal\Service\Integration\IntegrationRemover;

class DeleteIntegrationComponentsCommandHandler
{
	use ComponentAdapterTrait;

	public function __invoke(DeleteIntegrationComponentsCommand $command): IntegrationResult
	{
		$result = new IntegrationResult();

		$userId = $command->userId ?? (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return $result->addError(new IntegrationError(IntegrationError::USER_NOT_DEFINED));
		}

		$serviceLocator = ServiceLocator::getInstance();
		$integration = $serviceLocator->get(IntegrationRepository::class)->getById($command->integrationId);
		if ($integration === null)
		{
			return $result->addError(new IntegrationError(IntegrationError::INTEGRATION_NOT_FOUND));
		}

		$accessGuard = $serviceLocator->get(IntegrationAccessGuard::class);
		try
		{
			$presetData = $accessGuard->ensurePresetAvailable($integration->getElementCode());
			$accessGuard->ensureCanSave(
				$userId,
				$presetData,
				(int)$integration->getUserId(),
				$this->isApplicationPersonal($command->components),
			);
		}
		catch (IntegrationRefusalException $exception)
		{
			return $result->addError($exception->getError());
		}

		return $this->createIntegrationResult(
			$serviceLocator->get(IntegrationRemover::class)->removeComponents(
				$integration,
				$this->createComponentRemovalAdapters($command->components),
			),
		);
	}
}
