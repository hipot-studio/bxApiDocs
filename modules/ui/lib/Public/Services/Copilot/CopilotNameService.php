<?php

declare(strict_types=1);

namespace Bitrix\Ui\Public\Services\Copilot;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Feature;
use Bitrix\Ui\Public\Enum\Copilot\CopilotAgentName;
use Bitrix\Ui\Public\Enum\Copilot\CopilotModelName;
use Bitrix\Ui\Public\Enum\Copilot\CopilotName;

class CopilotNameService
{
	private static ?string $cachedZone = null;

	public function getCopilotName(): string
	{
		return $this->isWestZone() ? CopilotName::COPILOT->value : CopilotName::BITRIX_GPT->value;
	}

	public function getAgentShortName(): string
	{
		return $this->isAgentRenamed() ? $this->getRenamedAgentName() : $this->getCopilotName();
	}

	/** @return list<string> */
	public function getAgentSearchAliases(): array
	{
		return $this->isAgentRenamed()
			? [$this->getCopilotName(), ...CopilotAgentNameFallback::getRenamedAgentSearchAliases()]
			: []
		;
	}

	/** @deprecated Use getAgentName() for the agent or getModelName() for the model. */
	public function getCopilotAgentName(): string
	{
		return $this->isWestZone() ? CopilotAgentName::COPILOT->value : CopilotModelName::BITRIX_GPT->value;
	}

	public function getAgentName(): string
	{
		if ($this->isWestZone())
		{
			return CopilotAgentName::COPILOT->value;
		}

		return $this->isAgentRenamed() ? $this->getRenamedAgentName() : CopilotAgentName::BITRIX_GPT->value;
	}

	public function getModelName(): string
	{
		return $this->isWestZone() ? CopilotModelName::COPILOT->value : CopilotModelName::BITRIX_GPT->value;
	}

	/**
	 * Only the agent is renamed by the portal flag of its region.
	 * The answer is not cached: switching the flag back must restore the previous name.
	 */
	public function isAgentRenamed(): bool
	{
		return !$this->isWestZone() && $this->isRenamingFlagEnabled();
	}

	/** The portal flag is checked without a user; the display name follows the current interface language. */
	protected function isRenamingFlagEnabled(): bool
	{
		$flag = CopilotAgentNameFallback::getRenamingFlag($this->getPortalZone());

		return $flag !== null && $this->isFeatureEnabled($flag);
	}

	protected function isFeatureEnabled(string $flag): bool
	{
		return Feature::isEnabled($flag, new Feature\Context());
	}

	private function getRenamedAgentName(): string
	{
		return CopilotAgentNameFallback::getRenamedAgentName();
	}

	private function isWestZone(): bool
	{
		return CopilotAgentNameFallback::getRenamingFlag($this->getPortalZone()) === null;
	}

	protected function getPortalZone(): string
	{
		if (self::$cachedZone === null)
		{
			self::$cachedZone = strtolower(Application::getInstance()->getLicense()->getRegion() ?? 'en');
		}

		return self::$cachedZone;
	}
}
