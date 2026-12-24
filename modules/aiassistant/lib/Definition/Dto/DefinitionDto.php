<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use JsonSerializable;

class DefinitionDto implements JsonSerializable
{
	public function __construct(
		public readonly string $class,
		public readonly array $data,
		public readonly array $tools,
		public readonly ?string $uri = null,
	) {
	}

	public function jsonSerialize(): array
	{
		return array_filter([
			'class' => $this->class,
			'data' => $this->data,
			'tools' => $this->tools,
			'uri' => $this->uri,
		]);
	}
}
