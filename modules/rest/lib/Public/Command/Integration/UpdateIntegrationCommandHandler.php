<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\Internal\Access\Preset\IntegrationAccessGuard;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Internal\Service\Integration\PresetCompositionValidator;

class UpdateIntegrationCommandHandler
{
	use ComponentAdapterTrait;

	public function __invoke(UpdateIntegrationCommand $command): IntegrationResult
	{
		$result = new IntegrationResult();

		$userId = $command->userId ?? (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return $result->addError(new IntegrationError(IntegrationError::USER_NOT_DEFINED));
		}

		$serviceLocator = ServiceLocator::getInstance();
		$stored = $serviceLocator->get(IntegrationRepository::class)->getById($command->integrationId);
		if ($stored === null)
		{
			return $result->addError(new IntegrationError(IntegrationError::INTEGRATION_NOT_FOUND));
		}

		$accessGuard = $serviceLocator->get(IntegrationAccessGuard::class);
		try
		{
			$presetData = $accessGuard->ensurePresetAvailable($stored->getElementCode());
			$serviceLocator->get(PresetCompositionValidator::class)->ensureAllowed(
				$presetData,
				$this->getPresetFlags($command->components),
			);
			$accessGuard->ensureCanSave(
				$userId,
				$presetData,
				(int)$stored->getUserId(),
				$this->isApplicationPersonal($command->components),
			);
		}
		catch (IntegrationRefusalException $exception)
		{
			return $result->addError($exception->getError());
		}

		$regenerateWebhook = (int)$stored->getUserId() !== $userId && (int)$stored->getPasswordId() > 0;
		$integration = clone $stored;
		$integration->setUserId($userId);
		$this->applyIntegrationData($integration, $command->title, $command->scope, $command->query);

		return $this->saveIntegration($integration, $command->components, $regenerateWebhook);
	}
}
