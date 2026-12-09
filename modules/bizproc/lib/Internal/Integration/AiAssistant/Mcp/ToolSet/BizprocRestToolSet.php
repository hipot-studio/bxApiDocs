<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\Rest\V3\Mcp\ToolSet\RestToolSetProvider;

/**
 * The MCP tools of the REST V3 methods of bizproc marked with #[McpTool(toolSetCode: 'bizproc_rest')].
 * Neither the tariff nor the feature flag hides the tools: the methods refuse the call themselves.
 */
final class BizprocRestToolSet extends RestToolSetProvider
{
	public function getCode(): string
	{
		return 'bizproc_rest';
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto('Business processes', 'Read and change business process observers.');
	}

	protected function getOwnerModuleId(): string
	{
		return 'bizproc';
	}
}
