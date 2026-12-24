<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

use JsonSerializable;

final class CopilotMcpAuth implements JsonSerializable
{
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly ?string $icon,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'name' => $this->name,
			'icon' => $this->icon,
		];
	}

	public function jsonSerialize(): mixed
	{
		return $this->toArray();
	}
}
