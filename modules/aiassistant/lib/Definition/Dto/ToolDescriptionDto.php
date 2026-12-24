<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use JsonSerializable;

class ToolDescriptionDto implements JsonSerializable
{
	public function __construct(
		public readonly string $name,
		public readonly string $description,
		public readonly object $inputSchema,
		public readonly ?object $annotations = null,
	) {
	}

	public function jsonSerialize(): array
	{
		$result = [
			'name' => $this->name,
			'description' => $this->description,
			'inputSchema' => $this->inputSchema,
		];

		if ($this->annotations !== null)
		{
			$result['annotations'] = array_filter(
				(array)$this->annotations,
				static fn(mixed $value): bool => $value !== null,
			);
		}

		return $result;
	}
}
