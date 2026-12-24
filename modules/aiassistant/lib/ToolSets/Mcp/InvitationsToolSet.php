<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\Department\SearchDepartmentsTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\InviteLink\CreateInviteLinkTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\InviteLink\RevokeInviteLinkTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\User\BulkInviteTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\User\GetInvitationStatusTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\User\InviteByEmailTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\User\InviteByPhoneTool;
use Bitrix\Intranet\Internal\Integration\AiAssistant\Tools\User\ResendInvitationTool;

final class InvitationsToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_invitations';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::Invitations;
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'intranet',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix Invitations',
			'Inviting employees and working with invitation statuses.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				CreateInviteLinkTool::class,
				RevokeInviteLinkTool::class,
				BulkInviteTool::class,
				GetInvitationStatusTool::class,
				InviteByEmailTool::class,
				InviteByPhoneTool::class,
				ResendInvitationTool::class,
				# shared with mcp_hr
				SearchDepartmentsTool::class,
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
