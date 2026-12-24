<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\Internal\Access\Preset\IntegrationAccessGuard;
use Bitrix\Rest\Internal\Entity\Integration\Integration;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Service\Integration\IntegrationError;
use Bitrix\Rest\Internal\Service\Integration\PresetCompositionValidator;

class CreateIntegrationCommandHandler
{
	use ComponentAdapterTrait;

	public function __invoke(CreateIntegrationCommand $command): IntegrationResult
	{
		$result = new IntegrationResult();

		$userId = $command->userId ?? (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return $result->addError(new IntegrationError(IntegrationError::USER_NOT_DEFINED));
		}

		$serviceLocator = ServiceLocator::getInstance();
		$accessGuard = $serviceLocator->get(IntegrationAccessGuard::class);
		try
		{
			$presetData = $accessGuard->ensurePresetAvailable($command->elementCode);
			$serviceLocator->get(PresetCompositionValidator::class)->ensureAllowed(
				$presetData,
				$this->getPresetFlags($command->components),
			);
			$accessGuard->ensureCanSave(
				$userId,
				$presetData,
				null,
				$this->isApplicationPersonal($command->components),
			);
		}
		catch (IntegrationRefusalException $exception)
		{
			return $result->addError($exception->getError());
		}

		$integration = new Integration(
			$userId,
			$command->elementCode,
			'',
			outgoingNeeded: false,
			widgetNeeded: false,
			applicationNeeded: false,
		);
		$this->applyIntegrationData($integration, $command->title, $command->scope, $command->query);

		return $this->saveIntegration($integration, $command->components);
	}
}
