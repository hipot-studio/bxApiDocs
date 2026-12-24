<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use JsonSerializable;

class FilteredDefinitionDto implements JsonSerializable
{
	public function __construct(
		public readonly array $data = [],
		public readonly ?string $uri = null,
	) {
	}

	public function jsonSerialize(): array
	{
		return array_filter([
			'data' => $this->data,
			'uri' => $this->uri,
		]);
	}
}
