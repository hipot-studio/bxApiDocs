<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

final class DiskValueValidationResult
{
	private function __construct(
		public readonly bool $isValid,
		public readonly ?string $error,
		public readonly array $values,
		public readonly array $removedIds,
		public readonly array $activeIds,
		public readonly array $newOrigins,
	)
	{
	}

	public static function invalid(string $reason): self
	{
		return new self(false, $reason, [], [], [], []);
	}

	public static function accepted(array $values, array $removedIds, array $activeIds, array $newOrigins = []): self
	{
		return new self(true, null, $values, $removedIds, $activeIds, $newOrigins);
	}
}
