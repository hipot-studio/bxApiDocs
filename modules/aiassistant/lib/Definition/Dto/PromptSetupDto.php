<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Definition\Dto;

use Bitrix\AI\Engine\IEngine;

class PromptSetupDto
{
	public function __construct(
		public readonly ?IEngine $engine,
		public readonly array $markers = [],
		public readonly ?int $cost = null,
	) {
	}
}
