<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * DTO for response format with JSON schema
 */
class MartaResponseFormatDto implements Arrayable
{
	public function __construct(
		public readonly string $type,
		public readonly array|\stdClass|null $jsonSchema = null,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'type' => $this->type,
		];

		if ($this->jsonSchema !== null)
		{
			$result['jsonSchema'] = $this->jsonSchema;
		}

		return $result;
	}

	public static function createWithSchema(array|\stdClass $schema): self
	{
		return new self(
			type: 'json',
			jsonSchema: $schema,
		);
	}

	public static function createText(): self
	{
		return new self(type: 'text');
	}
}
