<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryChangeStageTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreate;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreateWithStages;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryRenameTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryUpdateStagesList;
use Bitrix\Crm\Integration\AiAssistant\Tools\CreateUserFieldTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageCreateTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageDeleteTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageRenameTool;

class DemoToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'demo_mcp';
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'crm',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Demo MCP',
			'Public Demo MCP Tool Set',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				CategoryRenameTool::class,
				CreateUserFieldTool::class,
//				StageCreateTool::class,
//				StageRenameTool::class,
//				CategoryChangeStageTool::class,
//				CategoryCreate::class,
//				CategoryCreateWithStages::class,
//				CategoryUpdateStagesList::class,
//				StageDeleteTool::class,
			],
		);
	}
}
