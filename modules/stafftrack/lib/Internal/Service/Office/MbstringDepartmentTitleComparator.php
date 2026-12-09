<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

final class MbstringDepartmentTitleComparator implements DepartmentTitleComparator
{
	public function compare(string $left, string $right): int
	{
		return strcmp(mb_strtolower($left), mb_strtolower($right));
	}
}
