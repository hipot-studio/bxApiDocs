<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Intranet\User\Access\Model\TargetUserModel;
use Bitrix\Intranet\User\Access\UserAccessController;
use Bitrix\Intranet\User\Access\UserActionDictionary;
use Bitrix\Intranet\Util;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\UserTable;
use Bitrix\StaffTrack\Dictionary\OfficeErrorCode;
use Bitrix\StaffTrack\Access\Model\UserModel;
use Bitrix\StaffTrack\Dictionary\OfficePresence;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentMemberReader;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\Intranet\ProfileVisibility;
use Bitrix\StaffTrack\Internal\Model\Office;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\EmployeeListVisibility;
use Bitrix\StaffTrack\Internal\Service\Office\OfficeSnapshotService;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;
use Bitrix\StaffTrack\Internal\Service\Office\ProfileAssignmentPolicy;
use Bitrix\StaffTrack\Item\EmployeeOfficeCard;
use Bitrix\StaffTrack\Item\OfficeWorkingHours;

class EmployeeOfficeProvider
{
	public const ERROR_USER_NOT_FOUND = 'STAFFTRACK_USER_NOT_FOUND';
	public const DEPARTMENT_PAGE_LIMIT = 100;

	public function getProfileCard(
		int $viewerId,
		int $employeeId,
		bool $allowSnapshotRender = true,
	): EmployeeOfficeCard
	{
		if (!$this->areOfficesAvailable())
		{
			return $this->isOfficesTariffLocked() && $this->canViewEmployee($viewerId, $employeeId)
				? EmployeeOfficeCard::tariffLocked()
				: EmployeeOfficeCard::unavailable()
			;
		}

		if (!$this->canViewEmployee($viewerId, $employeeId))
		{
			return EmployeeOfficeCard::unavailable();
		}

		$officeId = $this->getWorkingOfficeId($employeeId);
		$canAssign = $this->canAssign($viewerId, $employeeId, $officeId);
		if ($officeId === null)
		{
			return EmployeeOfficeCard::noOffice()->withCanAssign($canAssign);
		}

		$office = $this->getOffice($officeId);
		if ($office === null)
		{
			return EmployeeOfficeCard::noOffice()->withCanAssign($canAssign);
		}

		$latitude = (float)$office->getLatitude();
		$longitude = (float)$office->getLongitude();

		$card = EmployeeOfficeCard::available(
			$officeId,
			(string)$office->getTitle(),
			$allowSnapshotRender
				? $this->getSnapshotUrl($officeId, $latitude, $longitude)
				: $this->getStoredSnapshotUrl($officeId, $latitude, $longitude),
			$this->getAddress($office),
			$this->readPresence($viewerId, $employeeId, $officeId),
			$this->getWorkingHours($office),
		);

		return $card
			->withCanAssign($canAssign)
			->withCanUnassign($this->canUnassign($viewerId, $employeeId, $officeId))
		;
	}

	public function getLocation(int $viewerId, int $employeeId): Result
	{
		$result = new Result();

		if (!$this->userExists($employeeId))
		{
			return $result->addError(new Error('User not found', self::ERROR_USER_NOT_FOUND));
		}

		if (!$this->canViewEmployee($viewerId, $employeeId))
		{
			return $result->addError(new Error('Access to the employee denied', OfficeErrorCode::ACCESS_DENIED));
		}

		$card = $this->isOfficesTariffLocked()
			? EmployeeOfficeCard::tariffLocked()
			: $this->buildLocationCard($viewerId, $employeeId)
		;

		return $result->setData(['card' => $card]);
	}

	public function getDepartmentLocations(int $viewerId, int $departmentId, int $limit, int $offset): Result
	{
		$result = new Result();

		if (!$this->canViewDepartment($viewerId, $departmentId))
		{
			return $result->addError(new Error('Access to the department denied', OfficeErrorCode::ACCESS_DENIED));
		}

		$userIds = $this->getDepartmentMemberIds(
			$departmentId,
			min(max(1, $limit), self::DEPARTMENT_PAGE_LIMIT),
			max(0, $offset),
		);

		return $result->setData(['cards' => $this->buildLocationCards($viewerId, $userIds)]);
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, EmployeeOfficeCard>
	 */
	private function buildLocationCards(int $viewerId, array $userIds): array
	{
		$viewableUserIds = $this->filterViewableEmployees($viewerId, $userIds);
		$isTariffLocked = $viewableUserIds !== [] && $this->isOfficesTariffLocked();

		$officeIdByUserId = $isTariffLocked ? [] : $this->getWorkingOfficeIds($viewableUserIds);
		$offices = $this->getOffices(array_values(array_unique($officeIdByUserId)));
		$presence = $this->readPresences($viewerId, $officeIdByUserId, $offices);

		$cards = [];
		foreach ($userIds as $userId)
		{
			$office = $offices[$officeIdByUserId[$userId] ?? 0] ?? null;
			$cards[$userId] = match (true)
			{
				!in_array($userId, $viewableUserIds, true) => EmployeeOfficeCard::unavailable(),
				$isTariffLocked => EmployeeOfficeCard::tariffLocked(),
				$office === null => EmployeeOfficeCard::noOffice(),
				default => EmployeeOfficeCard::available(
					(int)$office->getId(),
					(string)$office->getTitle(),
					null,
					$this->getAddress($office),
					$presence[$userId] ?? null,
					$this->getWorkingHours($office),
				),
			};
		}

		return $cards;
	}

	/**
	 * @param array<int, int> $officeIdByUserId
	 * @param array<int, Office> $offices
	 * @return array<int, OfficePresence>
	 */
	private function readPresences(int $viewerId, array $officeIdByUserId, array $offices): array
	{
		$visibleOfficeIds = $this->filterOfficesWithVisibleStaff(array_keys($offices), $viewerId);

		$targets = [];
		foreach ($officeIdByUserId as $userId => $officeId)
		{
			if ($userId !== $viewerId && in_array($officeId, $visibleOfficeIds, true))
			{
				$targets[$userId] = $officeId;
			}
		}

		return $targets === [] ? [] : $this->getPresences($targets);
	}

	protected function canViewDepartment(int $viewerId, int $departmentId): bool
	{
		if ($viewerId <= 0 || $departmentId <= 0 || !$this->isIntranetModuleLoaded())
		{
			return false;
		}

		if (!$this->isIntranetUser($viewerId))
		{
			return false;
		}

		return $this->isAdmin($viewerId)
			|| in_array($departmentId, $this->getManagedDepartmentIds($viewerId), true)
		;
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	protected function filterViewableEmployees(int $viewerId, array $userIds): array
	{
		return (new ProfileVisibility())->filterVisible($viewerId, $userIds);
	}

	protected function isAdmin(int $userId): bool
	{
		return UserModel::createFromId($userId)->isAdmin();
	}

	/**
	 * @return int[]
	 */
	protected function getManagedDepartmentIds(int $userId): array
	{
		return array_map('intval', DepartmentProvider::getManagedDepartmentIds($userId));
	}

	/**
	 * @return int[]
	 */
	protected function getDepartmentMemberIds(int $departmentId, int $limit, int $offset): array
	{
		if (!Loader::includeModule('humanresources'))
		{
			return [];
		}

		return (new DepartmentMemberReader())->readDirectUserIdsPage($departmentId, $limit, $offset);
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, int>
	 */
	protected function getWorkingOfficeIds(array $userIds): array
	{
		return (new OfficeEmployeeRepository())->getWorkingOfficeIdsByUserIds($userIds);
	}

	/**
	 * @param int[] $officeIds
	 * @return array<int, Office>
	 */
	protected function getOffices(array $officeIds): array
	{
		$offices = [];
		foreach ((new OfficeRepository())->getByIds($officeIds) as $office)
		{
			$offices[(int)$office->getId()] = $office;
		}

		return $offices;
	}

	/**
	 * @param int[] $officeIds
	 * @return int[]
	 */
	protected function filterOfficesWithVisibleStaff(array $officeIds, int $viewerId): array
	{
		return (new EmployeeListVisibility())->filterVisible($officeIds, $viewerId);
	}

	/**
	 * @param array<int, int> $officeIdByUserId
	 * @return array<int, OfficePresence>
	 */
	protected function getPresences(array $officeIdByUserId): array
	{
		return (new PresenceService())->getStatusesInOffices($officeIdByUserId);
	}

	private function buildLocationCard(int $viewerId, int $employeeId): EmployeeOfficeCard
	{
		$officeId = $this->getWorkingOfficeId($employeeId);
		$office = $officeId === null ? null : $this->getOffice($officeId);
		if ($officeId === null || $office === null)
		{
			return EmployeeOfficeCard::noOffice();
		}

		return EmployeeOfficeCard::available(
			$officeId,
			(string)$office->getTitle(),
			null,
			$this->getAddress($office),
			$this->readPresence($viewerId, $employeeId, $officeId),
			$this->getWorkingHours($office),
		);
	}

	private function canUnassign(int $viewerId, int $employeeId, int $officeId): bool
	{
		try
		{
			return $this->getProfileAssignmentPolicy()->canUnassignFrom($viewerId, $employeeId, $officeId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	private function canAssign(int $viewerId, int $employeeId, ?int $officeId): bool
	{
		try
		{
			return $this->getProfileAssignmentPolicy()->hasAssignableOffice($viewerId, $employeeId, $officeId);
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function getProfileAssignmentPolicy(): ProfileAssignmentPolicy
	{
		return new ProfileAssignmentPolicy();
	}

	public function canCaptureSnapshot(int $officeId): bool
	{
		$office = $this->getOffice($officeId);
		if ($office === null)
		{
			return false;
		}

		return $this->canCaptureOfficeSnapshot(
			$officeId,
			(float)$office->getLatitude(),
			(float)$office->getLongitude(),
		);
	}

	protected function canCaptureOfficeSnapshot(int $officeId, float $latitude, float $longitude): bool
	{
		return (new OfficeSnapshotService())->canCapture($officeId, $latitude, $longitude);
	}

	protected function areOfficesAvailable(): bool
	{
		return $this->getOfficesAvailability()->isAccessible();
	}

	protected function isOfficesTariffLocked(): bool
	{
		return $this->getOfficesAvailability()->isTariffLocked();
	}

	protected function getOfficesAvailability(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	public function canViewEmployee(int $viewerId, int $employeeId): bool
	{
		if ($viewerId <= 0 || $employeeId <= 0)
		{
			return false;
		}

		if (!$this->isIntranetModuleLoaded())
		{
			return false;
		}

		// The office directory is of the company: every other entrance to it turns away a caller from
		// the outside, and the profile of an extranet user would otherwise answer about his own office.
		if (!$this->isIntranetUser($viewerId))
		{
			return false;
		}

		return $this->checkViewAccess($viewerId, $employeeId);
	}

	protected function userExists(int $userId): bool
	{
		return $userId > 0 && UserTable::getCount(['=ID' => $userId]) > 0;
	}

	protected function isIntranetModuleLoaded(): bool
	{
		return Loader::includeModule('intranet');
	}

	protected function isIntranetUser(int $userId): bool
	{
		return Util::isIntranetUser($userId);
	}

	protected function checkViewAccess(int $viewerId, int $employeeId): bool
	{
		return UserAccessController::getInstance($viewerId)
			->check(UserActionDictionary::VIEW, TargetUserModel::createFromId($employeeId))
		;
	}

	protected function getWorkingOfficeId(int $employeeId): ?int
	{
		if ($employeeId <= 0)
		{
			return null;
		}

		return (new OfficeEmployeeRepository())->getWorkingOfficeIdByUserId($employeeId);
	}

	protected function getOffice(int $officeId): ?Office
	{
		return (new OfficeRepository())->getById($officeId);
	}

	protected function getAddress(Office $office): ?string
	{
		$address = trim((string)$office->getAddress());

		return $address === '' ? null : $address;
	}

	protected function getWorkingHours(Office $office): ?OfficeWorkingHours
	{
		$from = $office->getWorkTimeFrom();
		$to = $office->getWorkTimeTo();

		return OfficeWorkingHours::fromMinutes(
			$from === null ? null : (int)$from,
			$to === null ? null : (int)$to,
		);
	}

	protected function getSnapshotUrl(int $officeId, float $latitude, float $longitude): ?string
	{
		return (new OfficeSnapshotService())->getUrl($officeId, $latitude, $longitude);
	}

	protected function getStoredSnapshotUrl(int $officeId, float $latitude, float $longitude): ?string
	{
		return (new OfficeSnapshotService())->getStoredUrl($officeId, $latitude, $longitude);
	}

	protected function readPresence(int $viewerId, int $employeeId, int $officeId): ?OfficePresence
	{
		if ($viewerId === $employeeId || !$this->isEmployeeListVisibleTo($officeId, $viewerId))
		{
			return null;
		}

		return $this->getPresence($officeId, $employeeId);
	}

	protected function isEmployeeListVisibleTo(int $officeId, int $viewerId): bool
	{
		return (new EmployeeListVisibility())->isVisibleTo($officeId, $viewerId);
	}

	protected function getPresence(int $officeId, int $employeeId): OfficePresence
	{
		return (new PresenceService())->getStatuses($officeId, [$employeeId])[$employeeId] ?? OfficePresence::UNKNOWN;
	}
}
