<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Dto;

use Bitrix\AiAssistant\Core\Enum\VibePlusLimitState;

class WestLimitMessageDto
{
	public function __construct(
		public readonly string $text,
		public readonly VibePlusLimitState $state,
		public readonly ?string $sliderCode,
		public readonly bool $suppressSupportButton = false,
	)
	{
	}
}
