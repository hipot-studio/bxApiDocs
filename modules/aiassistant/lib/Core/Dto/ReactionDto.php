<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

final class ReactionDto
{
	public function __construct(
		public readonly int $chatId,
		public readonly int $authorId,
		public readonly int $messageId,
		public readonly string $reactionType,
		public readonly string $reactionCode,
	)
	{
	}
}