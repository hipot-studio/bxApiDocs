<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryChangeStageTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreate;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreateDeal;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryCreateWithStages;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryDeleteTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryMoveItems;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryRenameTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\CategoryUpdateStagesList;
use Bitrix\Crm\Integration\AiAssistant\Tools\CreateUserFieldTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\Search\DealCategoryListTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\Search\DealStageListTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\Search\LeadStageListTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageCreateTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageDeleteTool;
use Bitrix\Crm\Integration\AiAssistant\Tools\StageRenameTool;

final class CrmToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_crm';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::Crm;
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
			'Bitrix CRM',
			'Deals, funnels, stages and CRM fields.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				DealStageListTool::class,
				DealCategoryListTool::class,
				LeadStageListTool::class,
				CategoryChangeStageTool::class,
				CategoryCreate::class,
				CategoryCreateDeal::class,
				CategoryCreateWithStages::class,
				CategoryDeleteTool::class,
				CategoryMoveItems::class,
				CategoryRenameTool::class,
				CategoryUpdateStagesList::class,
				CreateUserFieldTool::class,
				StageCreateTool::class,
				StageDeleteTool::class,
				StageRenameTool::class,
			],
		);
	}

	// Product MCP scope: published to the external MCP catalog only, hidden from internal lists.
	public function canList(int $userId): bool
	{
		return false;
	}

	public function isVisibleInInternalIndex(): bool
	{
		return false;
	}
}
