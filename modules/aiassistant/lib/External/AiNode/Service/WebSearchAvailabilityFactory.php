<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Service;

use Bitrix\AI\Tuning\Manager as AITuningManager;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Core\Service\Capability\SkillsResolver;
use Bitrix\AiAssistant\DataProviders\PortalProvider;
use Bitrix\AiAssistant\Integrations\AI\WebSearchSettings;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;
use Bitrix\Rest\Infrastructure\Market\MarketSubscription;

final class WebSearchAvailabilityFactory
{
	public function isAvailable(): bool
	{
		static $isAvailable = null;
		if ($isAvailable === null)
		{
			$isAvailable = $this->create()->check()->isSuccess();
		}

		return $isAvailable;
	}

	public function create(): WebSearchAvailability
	{
		$region = $this->getRegion();

		return new WebSearchAvailability(
			new Feature(),
			$this->buildSkillsResolver(),
			$this->isAiTuningEnabled(),
			$region,
			in_array($region, ['ru', 'by'], true) ? $this->isMarketplaceSubscriptionAvailable() : true,
		);
	}

	private function buildSkillsResolver(): SkillsResolver
	{
		$config = Configuration::getInstance('aiassistant');
		$modifierClasses = $config->get('aiassistant.skills.modifiers') ?? [];
		$modifiers = [];
		foreach ($modifierClasses as $class)
		{
			$modifiers[] = new $class();
		}

		return new SkillsResolver($modifiers);
	}

	private function isAiTuningEnabled(): bool
	{
		if (!Loader::includeModule('ai'))
		{
			return false;
		}

		$settings = AITuningManager::getTuningStorage();

		return (bool)($settings[WebSearchSettings::ITEM_CHAT] ?? WebSearchSettings::DEFAULT_ENABLED);
	}

	private function getRegion(): string
	{
		$portalData = (new PortalProvider())->getData(0, '', ['PORTAL_REGION']);

		return (string)($portalData['PORTAL_REGION'] ?? '');
	}

	private function isMarketplaceSubscriptionAvailable(): bool
	{
		if (!Loader::includeModule('rest'))
		{
			return false;
		}

		return MarketSubscription::createByDefault()->isActive();
	}
}
