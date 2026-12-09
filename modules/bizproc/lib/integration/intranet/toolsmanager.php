<?php

namespace Bitrix\Bizproc\Integration\Intranet;

use Bitrix\Intranet\Settings\Tools;
use Bitrix\Main\Loader;

final class ToolsManager
{
	private static ?ToolsManager $instance = null;
	private bool $canUseIntranetToolsManager;

	private const AUTOMATION_TOOL_ID = 'automation';
	private const BIZPROC_TOOL_ID = 'bizproc';
	private const ROBOTS_TOOL_ID = 'robots';
	private const SCRIPTS_TOOL_ID = 'bizproc_script';
	private const AI_AGENTS_TOOL_ID = 'ai_agents';
	private const AI_AGENTS_UNAVAILABLE_SLIDER_CODE = 'limit_v2_bizproc_ai_agents_off';

	public static function getInstance(): self
	{
		if (self::$instance === null)
		{
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function __construct()
	{
		$this->canUseIntranetToolsManager = (
			Loader::includeModule('intranet')
			&& class_exists(\Bitrix\Intranet\Settings\Tools\ToolsManager::class)
		);
	}

	public function isAutomationAvailable(): bool
	{
		return $this->check(self::AUTOMATION_TOOL_ID);
	}

	public function isBizprocAvailable(): bool
	{
		return $this->check(self::BIZPROC_TOOL_ID) && $this->isAutomationAvailable();
	}

	public function isRobotsAvailable(): bool
	{
		return $this->check(self::ROBOTS_TOOL_ID) && $this->isAutomationAvailable();
	}

	public function isScriptsAvailable(): bool
	{
		return $this->check(self::SCRIPTS_TOOL_ID) && $this->isAutomationAvailable();
	}

	public function isAiAgentsAvailable(): bool
	{
		return $this->check(self::AI_AGENTS_TOOL_ID);
	}

	public function getBizprocUnavailableContent()
	{
		return $this->renderToolInaccessibility('limit_automation_off');
	}

	public function getAiAgentsUnavailableContent(): string
	{
		return $this->renderToolInaccessibility(self::AI_AGENTS_UNAVAILABLE_SLIDER_CODE);
	}

	public function getBizprocUnavailableSliderCode()
	{
		return 'limit_automation_off';
	}

	public function getRobotsUnavailableSliderCode()
	{
		return 'limit_crm_rules_off';
	}

	private function renderToolInaccessibility(string $sliderCode): string
	{
		ob_start();
		global $APPLICATION;
		$APPLICATION->IncludeComponent(
			'bitrix:intranet.tool.inaccessibility',
			'',
			[
				'SLIDER_CODE' => $sliderCode,
			],
		);

		return ob_get_clean();
	}

	private function check(string $toolId): bool
	{
		if ($this->canUseIntranetToolsManager)
		{
			return Tools\ToolsManager::getInstance()->checkAvailabilityByToolId($toolId);
		}

		return true;
	}
}
