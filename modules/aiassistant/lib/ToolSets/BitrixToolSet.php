<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\CrmToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\HrToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\InvitationsToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\MailToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\TasksToolSet;
use Bitrix\AiAssistant\ToolSets\Mcp\UsersChatToolSet;

/**
 * Alias of the full product catalog: the union of the six product tool sets.
 * The BI tool set is deliberately out; otherwise tokens issued for bitrix_mcp
 * would silently gain BI access.
 */
class BitrixToolSet extends BaseToolSet
{
	private const PRODUCT_TOOL_SETS = [
		TasksToolSet::class,
		CrmToolSet::class,
		UsersChatToolSet::class,
		HrToolSet::class,
		InvitationsToolSet::class,
		MailToolSet::class,
	];

	public function getCode(): string
	{
		return 'bitrix_mcp';
	}

	/**
	 * Kept explicit rather than composed from the product sets: a missing module
	 * must take down only its own group, not the whole catalog.
	 */
	public function getAdditionalRequiredModules(): array
	{
		return [
			'crm',
			'tasks',
			'socialnetwork',
			'intranet',
			'humanresources',
			'mail',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix MCP',
			'Public Bitrix MCP Tool Set',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		$tools = [];
		foreach (self::PRODUCT_TOOL_SETS as $toolSetClass)
		{
			$tools[] = (new $toolSetClass())->getUsesTools()->tools;
		}

		// search_departments belongs to two groups, so the union needs deduplication.
		return new UsesToolsDto(
			tools: array_values(array_unique(array_merge(...$tools))),
		);
	}
}
