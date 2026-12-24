<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

class UsesToolsDto
{
	/**
	 * @param array<class-string> $tools
	 */
	public function __construct(
		readonly public array $tools = [],
	)
	{
	}
}
