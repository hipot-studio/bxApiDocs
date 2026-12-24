<?php

declare(strict_types=1);

namespace Bitrix\AI\Integration\Ui;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

/**
 * Phrases with the #COPILOT_NAME# placeholder are shown only when the ui flag renames CoPilot in the West;
 * otherwise the previous phrases are kept as they were. An older ui has no such renaming.
 */
class CopilotWestRenaming
{
	public static function getInstance(): static
	{
		return ServiceLocator::getInstance()->get(static::class);
	}

	public function isRenamed(): bool
	{
		return $this->isUiRenamingAvailable() && $this->isUiRenamed();
	}

	/** @return array{'#COPILOT_NAME#': string} */
	public function getNameReplace(): array
	{
		return ['#COPILOT_NAME#' => $this->getCopilotName()];
	}

	/** The agent name of the renamed West, or null when ui cannot name it. */
	public function getAgentName(): ?string
	{
		return method_exists(CopilotNameService::class, 'getAgentShortName')
			? (new CopilotNameService())->getAgentShortName()
			: null
		;
	}

	protected function isUiRenamingAvailable(): bool
	{
		return class_exists(CopilotNameService::class) && method_exists(CopilotNameService::class, 'isWestRenamed');
	}

	protected function isUiRenamed(): bool
	{
		return (new CopilotNameService())->isWestRenamed();
	}

	protected function getCopilotName(): string
	{
		return (new CopilotNameService())->getCopilotName();
	}
}
