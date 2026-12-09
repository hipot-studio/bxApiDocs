<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Dto;

/**
 * A template an employee starts by the node of the manual start from the Automation section.
 */
final class ManualStartNodeTemplate
{
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $description,
		public readonly int $modifiedBy,
		public readonly bool $isPinned,
	)
	{}
}
