<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Message;

final class SourceData
{
	public function __construct(
		public readonly string $id,
		public readonly string $url,
		public readonly string $title,
		public readonly string $description,
	) {}

	public static function fromArray(array $raw): self
	{
		return new self(
			id: (string)($raw['id'] ?? ''),
			url: (string)($raw['url'] ?? ''),
			title: (string)($raw['title'] ?? ''),
			description: (string)($raw['description'] ?? ''),
		);
	}
}
