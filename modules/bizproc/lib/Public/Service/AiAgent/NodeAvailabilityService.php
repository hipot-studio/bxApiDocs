<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Service\AiAgent;

use Bitrix\AiAssistant\Config\Feature\AiNodeFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

class NodeAvailabilityService implements NodeAvailabilityServiceInterface
{
	private const REQUIRED_MODULE_ID = 'aiassistant';
	private const UNAVAILABLE_ERROR_CODE = 'BIZPROC_AI_AGENT_NODE_UNAVAILABLE';

	public function __construct(
		private readonly RegionAvailabilityServiceInterface $regionAvailabilityService,
	)
	{
	}

	public function isAvailable(): bool
	{
		return $this->isRequiredModuleAvailable()
			&& $this->regionAvailabilityService->isAvailable()
			&& (!$this->isBox() || $this->isBoxNodeFlagEnabled());
	}

	public function getUnavailableError(): Error
	{
		return new Error(
			Loc::getMessage('BIZPROC_AI_AGENT_NODE_UNAVAILABLE_ERROR') ?? '',
			self::UNAVAILABLE_ERROR_CODE,
		);
	}

	protected function isRequiredModuleAvailable(): bool
	{
		return Loader::includeModule(self::REQUIRED_MODULE_ID);
	}

	protected function isBox(): bool
	{
		return !ModuleManager::isModuleInstalled('bitrix24');
	}

	// box aiassistant ships the internal MCP alone: AI nodes stay off unless flagged on
	protected function isBoxNodeFlagEnabled(): bool
	{
		return class_exists(AiNodeFlag::class)
			&& Feature::isEnabled(AiNodeFlag::class);
	}
}
