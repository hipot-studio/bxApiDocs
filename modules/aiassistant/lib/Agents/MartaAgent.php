<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Agents;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Definition\Agent\BaseAgent;
use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\SystemPromptDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryChangeStageTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreate;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreateWithStages;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryRenameTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryUpdateStagesList;
use Bitrix\Crm\Integration\AiAssistant\Tools\CreateUserFieldTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageCreateTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageDeleteTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageRenameTool;
use Bitrix\Landing\Integration\AiAssistant\ToolSet\LandingToolSet;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\ToolSet\TasksToolSet;


class MartaAgent extends BaseAgent
{
	public function getAdditionalRequiredModules(): array
	{
		return [
			'crm',
			'tasks',
		];
	}

	public function getCode(): string
	{
		return 'marta';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Marta Agent',
			'Marta Agent Description',
		);
	}

	public function getSystemPrompt(): SystemPromptDto
	{
		return new SystemPromptDto(
			name: 'Marta Agent',
			promptCode: 'marta_ai_bitrix_agent',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		$tools = [
			CategoryRenameTool::class,
			CreateUserFieldTool::class,
			StageCreateTool::class,
			StageRenameTool::class,
			CategoryChangeStageTool::class,
			CategoryCreate::class,
			CategoryCreateWithStages::class,
			CategoryUpdateStagesList::class,
			StageDeleteTool::class,
		];

		$tools = $this->appendTasksTools($tools);
		$tools = $this->appendLandingTools($tools);

		return new UsesToolsDto($tools);
	}

	private function appendTasksTools(array $tools): array
	{
		if (!Feature::getInstance()->isCombineAllToolToDefaultAgentEnabled())
		{
			return $tools;
		}

		if (!Loader::includeModule('tasks'))
		{
			return $tools;
		}

		if (class_exists(TasksToolSet::class))
		{
			$toolSet = new TasksToolSet();
			$toolSet->loadAdditionalRequiredModules();
			$tools = array_merge($tools, $toolSet->getUsesTools()->tools);
		}

		return $tools;
	}

	private function appendLandingTools(array $tools): array
	{
		if (!Feature::getInstance()->isCombineAllToolToDefaultAgentEnabled())
		{
			return $tools;
		}

		if (!Loader::includeModule('landing'))
		{
			return $tools;
		}

		if (class_exists(LandingToolSet::class))
		{
			$toolSet = new LandingToolSet();
			$toolSet->loadAdditionalRequiredModules();
			$tools = array_merge($tools, $toolSet->getUsesTools()->tools);
		}

		return $tools;
	}

	public function canList(int $userId): bool
	{
		return true;
	}

	public function canRun(int $userId): bool
	{
		return true;
	}
}
