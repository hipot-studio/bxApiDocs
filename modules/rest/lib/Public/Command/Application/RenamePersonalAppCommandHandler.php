<?php

declare(strict_types=1);

namespace Bitrix\Rest\Public\Command\Application;

use Bitrix\Main\AccessDeniedException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Rest\Internal\Access\App\Model\AppModel;
use Bitrix\Rest\Internal\Access\AppAccessChecker;
use Bitrix\Rest\Internal\Access\User\Model\RestUserModel;
use Bitrix\Rest\Internal\Entity\Application\AppOrigin;
use Bitrix\Rest\Internal\Exception\Application\ApplicationNotFoundException;
use Bitrix\Rest\Internal\Repository\Application\AppRepository;
use Bitrix\Rest\Internal\Repository\IntegrationRepository;

class RenamePersonalAppCommandHandler
{
	private AppRepository $appRepository;

	public function __construct(
		?AppRepository $appRepository = null,
		private readonly IntegrationRepository $integrationRepository = new IntegrationRepository(),
	)
	{
		$this->appRepository = $appRepository ?? ServiceLocator::getInstance()->get('rest.repository.app');
	}

	public function __invoke(RenamePersonalAppCommand $command): bool
	{
		$user = RestUserModel::createFromId($command->userId);
		if ($user->getData() === null)
		{
			throw new AccessDeniedException('Acting user does not exist');
		}

		$app = $this->appRepository->getByClientId($command->clientId);
		if ($app === null)
		{
			throw new ApplicationNotFoundException($command->clientId);
		}

		if ($app->getOrigin() !== AppOrigin::Local)
		{
			throw new AccessDeniedException('Application is not a local application');
		}

		if (!AppModel::createFromApp($app)->isPersonal())
		{
			throw new AccessDeniedException('Application is not a personal application');
		}

		if (!(new AppAccessChecker($command->userId))->canUninstallPersonal($app))
		{
			throw new AccessDeniedException('User does not have rights to rename this personal application');
		}

		$appChanged = false;
		if ($command->title !== null && $app->getAppName() !== $command->title)
		{
			$app->setAppName($command->title);
			$appChanged = true;
		}
		foreach ($command->menuTitles as $languageId => $menuTitle)
		{
			if (($app->getLangs()->getMenuNames()[$languageId] ?? null) !== $menuTitle)
			{
				$app->setLang($languageId, $menuTitle);
				$appChanged = true;
			}
		}
		if ($appChanged)
		{
			$this->appRepository->save($app);
		}

		$integration = $this->integrationRepository->getByApplicationExternalId($command->clientId);
		if ($command->title !== null && $integration !== null && $integration->getTitle() !== $command->title)
		{
			$integration->setTitle($command->title);
			$this->integrationRepository->save($integration);
		}

		return true;
	}
}
