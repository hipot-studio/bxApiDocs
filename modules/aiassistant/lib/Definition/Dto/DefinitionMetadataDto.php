<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

class DefinitionMetadataDto
{
	public function __construct(
		readonly public string $name,
		readonly public string $description,
		readonly public bool $exclusive = false,
	) {
	}
}
