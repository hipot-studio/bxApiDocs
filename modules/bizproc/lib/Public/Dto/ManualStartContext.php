<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Dto;

use Bitrix\Bizproc\Starter\Enum\ManualStartSurface;

final class ManualStartContext
{
	public function __construct(
		public readonly string $moduleId,
		public readonly ManualStartSurface $surface,
	)
	{}

	public static function webEntry(string $moduleId, ManualStartSurface $surface): self
	{
		return new self($moduleId, $surface);
	}
}
