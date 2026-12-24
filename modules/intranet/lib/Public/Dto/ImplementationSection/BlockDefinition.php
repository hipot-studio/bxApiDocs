<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Dto\ImplementationSection;

final class BlockDefinition
{
	public function __construct(
		public readonly string $moduleId,
		public readonly string $code,
		public readonly string $title,
		public readonly string $iconCode,
		public readonly BlockAction $action,
		public readonly bool $isActive = false,
		public readonly bool $disabled = false,
		public readonly ?string $buttonText = null,
		public readonly string $description = '',
		public readonly bool $iconActive = false,
	)
	{
	}
}
