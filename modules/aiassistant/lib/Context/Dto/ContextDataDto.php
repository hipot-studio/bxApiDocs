<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Dto;

use Bitrix\AiAssistant\Context\Enum\BlockType;
use Bitrix\Main\Type\DateTime;

final class ContextDataDto
{
	public function __construct(
		public readonly string $entityId,
		public readonly string $key,
		public readonly array $value,
		public readonly BlockType $blockType = BlockType::Static,
		public readonly ?DateTime $expiresAt = null,
	) {
	}
}
