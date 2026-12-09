<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

final class CollatorDepartmentTitleComparator implements DepartmentTitleComparator
{
	public function __construct(
		private readonly \Collator $collator,
	)
	{
	}

	public function compare(string $left, string $right): int
	{
		return (int)$this->collator->compare($left, $right);
	}
}
