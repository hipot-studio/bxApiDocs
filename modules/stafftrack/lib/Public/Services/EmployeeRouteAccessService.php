<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Services;

use Bitrix\Intranet\Util;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Public\Provider\DepartmentProvider;

class EmployeeRouteAccessService
{
	public function isIntranetUser(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return $this->isIntranetModuleIncluded() && Util::isIntranetUser($userId);
	}

	protected function isIntranetModuleIncluded(): bool
	{
		return Loader::includeModule('intranet');
	}

	public function isActiveEmployee(int $employeeId): bool
	{
		return $this->filterActiveEmployees([$employeeId]) !== [];
	}

	/**
	 * @param list<int> $employeeIds
	 * @return list<int>
	 */
	public function filterActiveEmployees(array $employeeIds): array
	{
		return UserService::filterActiveRealUsers($employeeIds);
	}

	public function isAccessibleEmployee(int $viewerId, int $employeeId): bool
	{
		return DepartmentProvider::isAccessibleEmployee($viewerId, $employeeId);
	}

	public function canViewRoute(int $viewerId, int $employeeId): bool
	{
		if (!$this->isIntranetUser($viewerId) || !$this->isActiveEmployee($employeeId))
		{
			return false;
		}

		return $viewerId === $employeeId || $this->isAccessibleEmployee($viewerId, $employeeId);
	}

	public function getTimezoneOffset(int $employeeId): int
	{
		return (int)\CTimeZone::GetOffset($employeeId, true);
	}
}
