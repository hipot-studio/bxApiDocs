<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Provider\ImplementationSection;

use Bitrix\Intranet\Public\Dto\ImplementationSection\BlockDefinitionCollection;
use Bitrix\Intranet\Public\Event\OnCollectImplementationBlocksEvent;
use Bitrix\Intranet\Contract;
use Bitrix\Intranet\Entity\Collection\UserCollection;
use Bitrix\Intranet\Entity\User;
use Bitrix\Intranet\Internal\Config\Feature\ImplementationSectionFlag;
use Bitrix\Intranet\Internal\Entity\ImplementationSection\Page;
use Bitrix\Intranet\Internal\Integration\Main\Integrator\IntegratorInfoDto;
use Bitrix\Intranet\Internal\Integration\Main\Integrator\IntegratorInfoService;
use Bitrix\Intranet\Internal\Repository\ImplementationSection\PortalStateRepository;
use Bitrix\Intranet\Repository\UserRepository;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\UI\Spotlight;

class PageDataProvider
{
	private readonly PortalStateRepository $storage;
	private readonly Contract\Repository\UserRepository $userRepository;

	public function __construct(
		?PortalStateRepository $storage = null,
		?Contract\Repository\UserRepository $userRepository = null,
	)
	{
		$this->storage = $storage ?? new PortalStateRepository();
		$this->userRepository = $userRepository ?? new UserRepository();
	}

	public function getPage(int $userId): Page
	{
		$state = $this->storage->load();
		$responsibleIds = [];

		foreach ($state->getSections() as $section)
		{
			$responsibleId = $section->getResponsibleId();

			if ($responsibleId !== null && $responsibleId !== 0 && !in_array($responsibleId, $responsibleIds, true))
			{
				$responsibleIds[] = $responsibleId;
			}
		}

		return new Page(
			$state,
			$responsibleIds === [] ? new UserCollection() : $this->userRepository->findUsersByIds($responsibleIds),
			$this->getIntegratorInfo(),
			self::createOnboardingSpotlight()->isAvailable($userId),
		);
	}

	/** @return array{completed: int, total: int, percent: int} */
	public function getProgress(): array
	{
		return $this->storage->load()->getProgress()->toArray();
	}

	public function isAvailable(): bool
	{
		return Feature::isEnabled(ImplementationSectionFlag::class);
	}

	public function getModuleBlocks(): BlockDefinitionCollection
	{
		$event = new OnCollectImplementationBlocksEvent();

		$event->send();
		$blocks = new BlockDefinitionCollection();
		$codes = [];

		foreach ($event->getBlocks() as $definition)
		{
			$identity = $definition->moduleId . ':' . $definition->code;

			if (
				!$definition->isActive
				|| $definition->moduleId === ''
				|| !ModuleManager::isValidModule($definition->moduleId)
				|| !Loader::includeModule($definition->moduleId)
				|| preg_match('/^[a-z0-9_.-]+$/iD', $definition->code) !== 1
				|| trim($definition->title) === ''
				|| trim($definition->iconCode) === ''
				|| isset($codes[$identity])
			)
			{
				continue;
			}

			$codes[$identity] = true;
			$blocks->add($definition);
		}

		return $blocks;
	}

	public function getUser(int $userId): ?User
	{
		return $this->userRepository->getUserById($userId);
	}

	private function getIntegratorInfo(): IntegratorInfoDto
	{
		if (Loader::includeModule('bitrix24'))
		{
			return new IntegratorInfoDto(
				id: (int)\CBitrix24::getPartnerId(),
				name: Option::get('bitrix24', 'partner_name'),
				logo: Option::get('bitrix24', 'partner_logo'),
			);
		}

		return IntegratorInfoService::createByDefault()->getIntegratorInfo();
	}

	public static function createOnboardingSpotlight(): Spotlight
	{
		$spotlight = new Spotlight('intranet-implementation-section-onboarding');
		$spotlight->setUserType(Spotlight::USER_TYPE_ALL);
		$spotlight->setLifetime(0);

		return $spotlight;
	}
}
