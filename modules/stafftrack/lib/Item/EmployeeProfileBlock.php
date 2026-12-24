<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Item;

final class EmployeeProfileBlock
{
	public function __construct(
		public readonly ?EmployeeLocationBlock $block,
		public readonly bool $canAssign,
		public readonly ?int $currentOfficeId,
		public readonly ?string $currentOfficeTitle,
	) {}

	public static function none(): self
	{
		return new self(null, false, null, null);
	}
}
