<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ToolSets\Mcp;

use Bitrix\AiAssistant\Definition\Dto\DefinitionMetadataDto;
use Bitrix\AiAssistant\Definition\Dto\UsesToolsDto;
use Bitrix\AiAssistant\Definition\ToolSet\BaseToolSet;
use Bitrix\AiAssistant\Definition\ToolSet\ProductGroup;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Mailbox\ListMailboxesTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Mailbox\ListMailSendersTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\CreateCalendarEventFromEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\CreateChatFromEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\CreateCrmEmailActivityTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\CreateFeedPostFromEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\CreateTaskFromEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\ForwardEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\GetEmailContentTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\GetEmailThreadTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\ListMailRecipientsTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\MoveEmailsToFolderTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\RemoveCrmEmailActivityTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\ReplyToEmailTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\SearchEmailsByTasksTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\SearchEmailsTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\SearchEmployeeEmailsTool;
use Bitrix\Mail\Integration\AiAssistant\Service\Tool\Message\SendEmailTool;

final class MailToolSet extends BaseToolSet
{
	public function getCode(): string
	{
		return 'mcp_mail';
	}

	public function getProductGroup(): ?ProductGroup
	{
		return ProductGroup::Mail;
	}

	public function getAdditionalRequiredModules(): array
	{
		return [
			'mail',
		];
	}

	public function getMetadata(): DefinitionMetadataDto
	{
		return new DefinitionMetadataDto(
			'Bitrix Mail',
			'Reading, searching and sending emails, creating entities from an email.',
		);
	}

	public function getUsesTools(): UsesToolsDto
	{
		return new UsesToolsDto(
			tools: [
				ListMailboxesTool::class,
				ListMailSendersTool::class,
				SearchEmailsTool::class,
				SearchEmailsByTasksTool::class,
				GetEmailContentTool::class,
				GetEmailThreadTool::class,
				ListMailRecipientsTool::class,
				SearchEmployeeEmailsTool::class,
				SendEmailTool::class,
				ReplyToEmailTool::class,
				ForwardEmailTool::class,
				MoveEmailsToFolderTool::class,
				CreateCrmEmailActivityTool::class,
				RemoveCrmEmailActivityTool::class,
				CreateTaskFromEmailTool::class,
				CreateCalendarEventFromEmailTool::class,
				CreateChatFromEmailTool::class,
				CreateFeedPostFromEmailTool::class,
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
