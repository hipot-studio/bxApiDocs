<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use Bitrix\AiAssistant\Exceptions\InvalidArgumentException;

class SystemPromptDto
{
	public function __construct(
		readonly public string $name,
		readonly public ?string $text = null,
		readonly public ?string $promptCode = null,
	)
	{
		if (empty($this->text) && empty($this->promptCode))
		{
			throw new InvalidArgumentException('Either text or promptCode must be provided');
		}
	}
}
