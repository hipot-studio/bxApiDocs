<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\SearchUsersTool;
use Bitrix\Tasks\V2\Internal\Integration\AiAssistant\Service\Tool\SendChatMessageTool;

final class UsersChatToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_users_chat';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::UsersChat;
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'tasks',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix Users and Chats',
			'Basic work with portal users and chat messages.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				SearchUsersTool::class,
				SendChatMessageTool::class,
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
