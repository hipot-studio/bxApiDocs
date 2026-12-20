<?php

declare(strict_types=1);

namespace Bitrix\Call\Integration\AiAssistant\Mcp\ToolSet;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\Main\Loader;
use Bitrix\Rest\V3\Mcp\ToolSet\RestToolSetProvider;

Loader::requireModule('aiassistant');
Loader::requireModule('rest');

/**
 * The MCP tools of the REST V3 methods `call.followup.get` and `call.followup.list` marked with
 * #[McpTool(toolSetCode: 'call_rest_v3_followup')].
 *
 * A tool runs the action of the controller as the user of the request, so the follow-ups it reads - of calls and of
 * Sync meetings - are those the controller gives that user; the set adds no rights check of its own.
 */
final class FollowUpRestToolSet extends RestToolSetProvider
{
	public const CODE = 'call_rest_v3_followup';

	public function getCode(): string
	{
		return self::CODE;
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Call and Sync meeting follow-ups',
			'Read the follow-ups of Bitrix24 calls and Sync meetings available to the user: meeting metadata,'
				. ' transcription, AI overview, summary, insights and evaluation.',
		);
	}

	protected function getOwnerModuleId(): string
	{
		return 'call';
	}
}
