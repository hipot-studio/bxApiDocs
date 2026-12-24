<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\External\AiNode\Dto;

use Bitrix\Main\Type\Contract\Arrayable;

/**
 * DTO for Marta AI Node configuration
 * All fields are REQUIRED by the API - this is a simple data container, not a builder
 */
class MartaNodeDto implements Arrayable
{
	public function __construct(
		public readonly string $name,
		public readonly string $systemPrompt,
		public readonly MartaResponseFormatDto $responseFormat,
		public readonly ?string $additionalInstructions = null,
	)
	{
	}

	public function toArray(): array
	{
		$result = [
			'name' => $this->name,
			'systemPrompt' => $this->systemPrompt,
			'responseFormat' => $this->responseFormat->toArray(),
		];

		// Supplementary developer instructions (omitted when empty to keep payload minimal).
		if ($this->additionalInstructions !== null && $this->additionalInstructions !== '')
		{
			$result['additionalInstructions'] = $this->additionalInstructions;
		}

		return $result;
	}

	/**
	 * Create node with text response format
	 */
	public static function createWithText(string $name, string $systemPrompt, ?string $additionalInstructions = null): self
	{
		return new self($name, $systemPrompt, MartaResponseFormatDto::createText(), $additionalInstructions);
	}

	/**
	 * Create node with JSON schema response format
	 */
	public static function createWithJsonSchema(
		string $name,
		string $systemPrompt,
		array|\stdClass $schema,
		?string $additionalInstructions = null,
	): self
	{
		return new self($name, $systemPrompt, MartaResponseFormatDto::createWithSchema($schema), $additionalInstructions);
	}
}
