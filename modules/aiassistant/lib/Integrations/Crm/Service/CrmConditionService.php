<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Integrations\Crm\Service;

use Bitrix\AiAssistant\Trigger\Action\Service\PortalService;
use Bitrix\Main\Loader;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Crm\Integration\AI\ConfigurationDifference\ConfigurationProvider\DealFields;
use Bitrix\Crm\Integration\AI\ConfigurationDifference\ConfigurationProvider\DealStages;
use Bitrix\Crm\Integration\AI\ConfigurationDifference\DifferenceCalculator;
use Bitrix\Crm\Service\Container;
use Bitrix\Intranet\UI\LeftMenu\Preset\Crm;

class CrmConditionService
{
	private const NEED_PERCENTAGE = 30;

	private ?DifferenceCalculator $differenceCalculator = null;
	private readonly PortalService $portalService;

	public function __construct()
	{
		if (Loader::includeModule('crm'))
		{
			$this->differenceCalculator = ServiceLocator::getInstance()->get(DifferenceCalculator::class);
		}
		$this->portalService = ServiceLocator::getInstance()->get(PortalService::class);
	}

	public function hasLowCrmConfigurationPercentage(int $userId): bool
	{
		if ($this->differenceCalculator === null)
		{
			return false;
		}

		$dealStagesConfiguredPercentage = $this->differenceCalculator
			->calculate(new DealStages(userId: $userId))
			->configuredPercentage()
		;

		if ($dealStagesConfiguredPercentage < self::NEED_PERCENTAGE)
		{
			return true;
		}

		$dealFieldsConfiguredPercentage = $this->differenceCalculator
			->calculate(new DealFields(userId: $userId))
			->configuredPercentage()
		;

		return $dealFieldsConfiguredPercentage < self::NEED_PERCENTAGE;
	}

	public function isCrmSetupIncomplete(int $userId): bool
	{
		if (!Loader::includeModule('crm') || !Loader::includeModule('intranet'))
		{
			return false;
		}
		$differenceCalculator = $this->differenceCalculator;
		if ($differenceCalculator === null)
		{
			return false;
		}

		if ($this->portalService->getPortalPresetCode() !== Crm::CODE)
		{
			return false;
		}

		$dataStart = $this->portalService->getDatePortalStart();
		if ($dataStart === null)
		{
			return false;
		}

		$thirtyDaysAgo = (new \DateTime())->modify('-30 day')->getTimestamp();
		if ($thirtyDaysAgo >= $dataStart->getTimestamp())
		{
			return false;
		}

		if (!$this->isUserCrmAdmin($userId))
		{
			return false;
		}

		return $this->hasLowCrmConfigurationPercentage($userId);
	}

	private function isUserCrmAdmin(int $userId): bool
	{
		if (!Loader::includeModule('crm'))
		{
			return false;
		}

		$userPermissions = Container::getInstance()->getUserPermissions($userId);

		return $userPermissions->admin()->isCrmAdmin();
	}
}

