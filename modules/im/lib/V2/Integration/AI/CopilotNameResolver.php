<?php

namespace Bitrix\Im\V2\Integration\AI;

use Bitrix\Im\V2\Entity\User\Field\NameResolverInterface;
use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

class CopilotNameResolver implements NameResolverInterface
{
	private const CIS_ZONES = ['ru', 'by', 'kz', 'uz']; /** @see \Bitrix\AI\Facade\Bitrix24::CIS_ZONES */

	private static ?self $instance;
	private string $zone;

	private function __construct()
	{}

	public static function getInstance(): self
	{
		self::$instance ??= new self();

		return self::$instance;
	}

	public function resolveName(int $userId): ?string
	{
		if (AIHelper::getCopilotBotId() !== $userId)
		{
			return null;
		}

		return $this->getName();
	}

	public function resolveFirstName(int $userId): ?string
	{
		if (AIHelper::getCopilotBotId() !== $userId)
		{
			return null;
		}

		return $this->getName();
	}

	public function getName(): string
	{
		if (Loader::includeModule('ui'))
		{
			return (new CopilotNameService())->getCopilotName();
		}

		/** @see \Bitrix\Ui\Public\Enum\Copilot\CopilotName */
		return $this->isWestZone()
			? 'CoPilot'
			: 'BitrixGPT'
		;
	}

	public function getAgentName(): string
	{
		if ($this->isUiAgentNameAvailable())
		{
			return (new CopilotNameService())->getAgentName();
		}

		/** @see \Bitrix\Ui\Public\Enum\Copilot\CopilotAgentName */
		return $this->isWestZone()
			? 'CoPilot Agent'
			: 'BitrixGPT Agent'
		;
	}

	public function getLegacyAgentName(): string
	{
		if ($this->isUiAvailable())
		{
			return (new CopilotNameService())->getCopilotAgentName();
		}

		return $this->isWestZone()
			? 'CoPilot Agent'
			: 'BitrixGPT 5.6 Agent 1M'
		;
	}

	public function getModelName(): string
	{
		if ($this->isUiModelNameAvailable())
		{
			return (new CopilotNameService())->getModelName();
		}

		/** @see \Bitrix\Ui\Public\Enum\Copilot\CopilotModelName */
		return $this->isWestZone()
			? 'CoPilot 5.6 Agent 1M'
			: 'BitrixGPT 5.6 Agent 1M'
		;
	}

	protected function isUiAvailable(): bool
	{
		return Loader::includeModule('ui');
	}

	protected function isUiAgentNameAvailable(): bool
	{
		return $this->isUiAvailable() && method_exists(CopilotNameService::class, 'getAgentName');
	}

	// im can reach a portal before the ui update that adds the model name.
	protected function isUiModelNameAvailable(): bool
	{
		return $this->isUiAvailable() && method_exists(CopilotNameService::class, 'getModelName');
	}

	private function isWestZone(): bool
	{
		$zone = $this->getPortalZone();

		return !in_array($zone, self::CIS_ZONES, true);
	}

	protected function getPortalZone(): string
	{
		$this->zone ??= strtolower(Application::getInstance()->getLicense()->getRegion() ?? 'en');

		return $this->zone;
	}
}
