<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Integration;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Rest\Engine\Access;
use Bitrix\Rest\Internal\Access\Preset\IntegrationAccessGuard;
use Bitrix\Rest\Internal\Exception\Integration\IntegrationRefusalException;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;
use Bitrix\Rest\Internal\Service\Integration\IntegrationRemover;

class DeleteIntegrationCommandHandler
{
	use ComponentAdapterTrait;

	public function __invoke(DeleteIntegrationCommand $command): IntegrationResult
	{
		try
		{
			$serviceLocator = ServiceLocator::getInstance();
			$integration = $serviceLocator->get(IntegrationRepository::class)->getById($command->integrationId);
			if ($integration === null)
			{
				return new IntegrationResult();
			}

			$userId = $command->userId ?? (int)CurrentUser::get()->getId();
			try
			{
				$serviceLocator->get(IntegrationAccessGuard::class)->ensureCanDelete(
					$userId,
					(int)$integration->getUserId(),
				);
			}
			catch (IntegrationRefusalException $exception)
			{
				return (new IntegrationResult())->addError($exception->getError());
			}

			return $this->createIntegrationResult(
				$serviceLocator->get(IntegrationRemover::class)->removeIntegration(
					$integration,
					$this->createRemovalAdapters($integration),
				),
			);
		}
		finally
		{
			Access::getActiveEntity(true);
		}
	}
}
