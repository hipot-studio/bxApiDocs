<?php

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Access\OfficeStewardship;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeStanding;
use Bitrix\StaffTrack\Internal\Integration\Intranet\ProfileVisibility;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;

class ProfileAssignmentPolicy
{
	private ?EmployeeListVisibility $employeeListVisibility = null;
	private ?EmployeeEligibility $employeeEligibility = null;
	private ?ProfileVisibility $profileVisibility = null;
	private ?OfficeEmployeeRepository $officeEmployeeRepository = null;
	private ?OfficeRepository $officeRepository = null;

	public function getScope(int $actorId, int $employeeId): OfficeScope
	{
		if ($actorId <= 0 || $employeeId <= 0)
		{
			return OfficeScope::none();
		}

		if ($this->getEmployeeEligibility()->standingOf($employeeId) !== EmployeeStanding::Eligible)
		{
			return OfficeScope::none();
		}

		if ($actorId === $employeeId)
		{
			return $this->getEmployeeListVisibility()->getVisibleScope($actorId);
		}

		if ($this->getOfficeCustody()->isMember($actorId))
		{
			return OfficeScope::all();
		}

		$managedOfficeIds = $this->getOfficeStewardship()->getManagedOfficeIds($actorId);
		if ($managedOfficeIds === [])
		{
			return OfficeScope::none();
		}

		if ($this->isAssigned($employeeId) && !$this->canViewProfile($actorId, $employeeId))
		{
			return OfficeScope::none();
		}

		return OfficeScope::listed($managedOfficeIds);
	}

	public function canAssignTo(int $actorId, int $employeeId, int $officeId, OfficeStaffVisibility $mode): bool
	{
		return $this->getScope($actorId, $employeeId)->contains($officeId, $mode);
	}

	public function canUnassignFrom(int $actorId, int $employeeId, int $officeId): bool
	{
		if ($actorId <= 0 || $employeeId <= 0 || $officeId <= 0)
		{
			return false;
		}

		if ($this->getEmployeeEligibility()->standingOf($employeeId) !== EmployeeStanding::Eligible)
		{
			return false;
		}

		if ($actorId === $employeeId || $this->getOfficeCustody()->isMember($actorId))
		{
			return true;
		}

		if (!in_array($officeId, $this->getOfficeStewardship()->getManagedOfficeIds($actorId), true))
		{
			return false;
		}

		return $this->canViewProfile($actorId, $employeeId);
	}

	public function hasAssignableOffice(int $actorId, int $employeeId, ?int $currentOfficeId): bool
	{
		$scope = $this->getScope($actorId, $employeeId);
		if ($scope->isEmpty())
		{
			return false;
		}

		return $this->getOfficeRepository()->hasAnyInScope($scope, $currentOfficeId ?? 0);
	}

	protected function getEmployeeListVisibility(): EmployeeListVisibility
	{
		return $this->employeeListVisibility ??= new EmployeeListVisibility();
	}

	protected function getOfficeCustody(): OfficeCustody
	{
		return OfficeCustody::getInstance();
	}

	protected function getOfficeStewardship(): OfficeStewardship
	{
		return OfficeStewardship::getInstance();
	}

	protected function getEmployeeEligibility(): EmployeeEligibility
	{
		return $this->employeeEligibility ??= new EmployeeEligibility();
	}

	protected function getProfileVisibility(): ProfileVisibility
	{
		return $this->profileVisibility ??= new ProfileVisibility();
	}

	protected function getOfficeEmployeeRepository(): OfficeEmployeeRepository
	{
		return $this->officeEmployeeRepository ??= new OfficeEmployeeRepository();
	}

	protected function getOfficeRepository(): OfficeRepository
	{
		return $this->officeRepository ??= new OfficeRepository();
	}

	private function isAssigned(int $employeeId): bool
	{
		return isset($this->getOfficeEmployeeRepository()->getOfficeIdsByUserIds([$employeeId])[$employeeId]);
	}

	private function canViewProfile(int $actorId, int $employeeId): bool
	{
		return $this->getProfileVisibility()->filterVisible($actorId, [$employeeId]) !== [];
	}
}
