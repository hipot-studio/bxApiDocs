<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

class ModuleBlockDto extends Dto
{
	/** @param array{type: string, value: string} $action */
	public function __construct(
		public readonly string $moduleId,
		public readonly string $code,
		public readonly string $title,
		public readonly string $description,
		public readonly string $iconCode,
		public readonly array $action,
		public readonly bool $disabled,
		public readonly ?string $buttonText = null,
		public readonly bool $iconActive = false,
	)
	{
	}
}
