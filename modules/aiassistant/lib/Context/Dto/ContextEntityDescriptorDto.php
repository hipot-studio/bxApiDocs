<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Context\Dto;

final class ContextEntityDescriptorDto
{
	public function __construct(
		public readonly string $type,
		public readonly string $id,
		public readonly array $keys = [],
	) {
	}
}
