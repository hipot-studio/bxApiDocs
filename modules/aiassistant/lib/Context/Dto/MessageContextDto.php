<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Dto;

final class MessageContextDto
{
	/**
	 * @param list<int> $mcpAuthIds
	 */
	public function __construct(
		public readonly int $userId,
		public readonly int $chatId,
		public readonly array $mcpAuthIds = [],
		public readonly ?int $beforeMessageId = null,
		public readonly ?int $senderBotId = null,
	)
	{
	}
}
