<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Dto;

/**
 * A manual start trigger of a template and the document type the trigger expects.
 */
final class ManualStartTrigger
{
	/**
	 * @param array{0: string, 1: string, 2: string} $documentType
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $type,
		public readonly array $documentType,
		public readonly string $title,
	)
	{}
}
