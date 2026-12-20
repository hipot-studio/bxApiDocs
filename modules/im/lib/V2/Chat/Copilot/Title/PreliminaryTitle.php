<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Chat\Copilot\Title;

final class PreliminaryTitle
{
	public function __construct(
		public readonly string $title,
		public readonly string $sourceType,
		public readonly int $sourceMessageId,
	) {}
}
