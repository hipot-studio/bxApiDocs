<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\DataProviders;

use Bitrix\AiAssistant\Context\Contract\AbstractDataProvider;
use Bitrix\Intranet\UI\LeftMenu\Preset\Manager;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Configuration;
use Bitrix\Main\Loader;
use Bitrix\Main\ModuleManager;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class PortalProvider extends AbstractDataProvider
{
	protected string $moduleId = 'main';

	protected array $supportedKeys = [
		'PORTAL_TARIFF',
		'PORTAL_REGION',
		'PORTAL_PRODUCT_EDITION',
		'PORTAL_QUALIFICATION',
		'SEARCH_PROVIDER',
		'COPILOT_NAME',
	];

	public function getData(int $userId, string $entityId, array $keys): array
	{
		$keys = $this->sanitizeKeys($keys);

		$return = [];
		foreach ($keys as $key)
		{
			$return[$key] = $this->getValue($key);
		}

		return $return;
	}

	public function getEntityType(): string
	{
		return 'PORTAL';
	}

	protected function getValue(string $key): mixed
	{
		return match ($key)
		{
			'PORTAL_TARIFF' => $this->getTariff(),
			'PORTAL_REGION' => $this->getRegion(),
			'PORTAL_PRODUCT_EDITION' => $this->getEdition(),
			'PORTAL_QUALIFICATION' => $this->getQualification(),
			'SEARCH_PROVIDER' => $this->getSearchProvider(),
			'COPILOT_NAME' => $this->getCopilotAgentName(),
			default => null,
		};
	}

	// The key name is fixed by the ai_service context contract (context.portal.COPILOT_NAME),
	// while the assistant introduces itself in prompts under its agent name.
	private function getCopilotAgentName(): ?string
	{
		if (!Loader::includeModule('ui') || !class_exists(CopilotNameService::class))
		{
			return null;
		}

		return (new CopilotNameService())->getCopilotAgentName();
	}

	private function getTariff(): string
	{
		if (!ModuleManager::isModuleInstalled('bitrix24'))
		{
			return Application::getInstance()->getLicense()->getName();
		}

		return sprintf('%s (%s)', \CBitrix24::getLicenseName(), \CBitrix24::getLicenseType());
	}

	private function getRegion(): string
	{
		return Application::getInstance()->getLicense()->getRegion();
	}

	private function getEdition(): string
	{
		/**
		 * @todo Now we doesn't support on_premise mode correctly. Temporary state ;)
		 * return ModuleManager::isModuleInstalled('bitrix24') ? 'cloud' : 'on_premise';
		 */

		return 'cloud';
	}

	private function getSearchProvider(): string
	{
		$region = $this->getRegion();
		$config = Configuration::getInstance('aiassistant')->get('search_provider') ?? [];
		$zones = $config['zones'] ?? [];

		if ($region !== '' && isset($zones[$region]))
		{
			return $zones[$region];
		}

		return $config['default'] ?? 'tavily';
	}

	private function getQualification(): ?string
	{
		if (!Loader::includeModule('intranet') || !Loader::includeModule('crm'))
		{
			return null;
		}

		$preset = Manager::getPreset();

		return $preset->getName();
	}
}
