<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\MessageType;
use JsonSerializable;

class MessageDto implements JsonSerializable
{
	public function __construct(
		public readonly int $id,
		public readonly int $chatId,
		public readonly int $authorId,
		public readonly MessageType $type,
		public readonly string $content,
		public readonly array $params,
		public readonly string $dateCreate,
		public readonly array $attachments = [],
	)
	{
	}

	public function jsonSerialize(): array
	{
		return [
			'id' => $this->id,
			'chatId' => $this->chatId,
			'authorId' => $this->authorId,
			'type' => $this->type->value, // Enums need to be converted to scalar
			'content' => $this->content,
			'params' => $this->params,
			'dateCreate' => $this->dateCreate,
			'attachments' => $this->attachments,
		];
	}
}
