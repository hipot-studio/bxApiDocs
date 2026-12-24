<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Internal\Service\Office\DayStart\OfficeOnlyStartGuard;

final class OfficeOnlyStartProvider
{
	public function __construct(private ?OfficeOnlyStartGuard $guard = null)
	{
	}

	public function isEffective(int $userId, ?int $now = null): bool
	{
		return ($this->guard ??= new OfficeOnlyStartGuard())->isEffective($userId, $now);
	}
}
