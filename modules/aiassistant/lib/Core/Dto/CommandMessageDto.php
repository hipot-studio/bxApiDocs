<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

class CommandMessageDto
{
	public function __construct(
		readonly int $userId,
		readonly int $chatId,
		readonly string $messageId,
		readonly string $message,
		readonly string $command,
		readonly array $commandData,
		readonly string $platform = 'web',
	)
	{
	}
}
