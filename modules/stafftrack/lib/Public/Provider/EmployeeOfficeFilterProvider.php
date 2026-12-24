<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Access\OfficeCustody;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;

class EmployeeOfficeFilterProvider
{
	public function isAvailableTo(int $viewerId): bool
	{
		if ($viewerId <= 0)
		{
			return false;
		}

		return $this->getOfficesAvailability()->isAccessible()
			&& $this->getOfficeCustody()->isMember($viewerId)
		;
	}

	/**
	 * @return array<int, string>
	 */
	public function getOfficeTitles(): array
	{
		return $this->getOfficeRepository()->getAllTitles();
	}

	public function getAnyOfficeUserIdsSql(): string
	{
		return $this->getRepository()->getAnyOfficeUserIdsSql();
	}

	/**
	 * @param int[] $officeIds
	 */
	public function getAssignedUserIdsSql(array $officeIds): ?string
	{
		return $this->getRepository()->getAssignedUserIdsSql($officeIds);
	}

	protected function getOfficesAvailability(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function getOfficeCustody(): OfficeCustody
	{
		return OfficeCustody::getInstance();
	}

	protected function getRepository(): OfficeEmployeeRepository
	{
		return new OfficeEmployeeRepository();
	}

	protected function getOfficeRepository(): OfficeRepository
	{
		return new OfficeRepository();
	}
}
