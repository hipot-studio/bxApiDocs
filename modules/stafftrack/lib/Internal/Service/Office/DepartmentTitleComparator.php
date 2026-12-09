<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

interface DepartmentTitleComparator
{
	public function compare(string $left, string $right): int;
}
