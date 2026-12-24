<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Service\Dto;

final class ChatResolutionResult
{
	public function __construct(
		public readonly int $chatId,
		public readonly bool $isNew,
		public readonly ?bool $initialMessageSent = null,
	) {}
}
