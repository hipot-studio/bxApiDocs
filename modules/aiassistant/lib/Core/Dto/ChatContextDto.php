<?php

namespace Bitrix\AiAssistant\Core\Dto;


class ChatContextDto
{
	public function __construct(
		readonly int $chatId,
		readonly int $userId,
		readonly int $botId,
		readonly int $lastMessageId,
		readonly ?string $contextId = null,
		readonly bool $shouldReplyToParent = false,
	)
	{
	}
}
