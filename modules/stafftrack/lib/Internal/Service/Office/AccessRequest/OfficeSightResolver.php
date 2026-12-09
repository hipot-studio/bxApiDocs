<?php

namespace Bitrix\StaffTrack\Internal\Service\Office\AccessRequest;

use Bitrix\StaffTrack\Integration\HumanResources\DepartmentAccess;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\CustodyRoleGateway;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;

/**
 * Finds, among a set of people, those who see the staff of an office without a grant: the people assigned to it
 * and the circle that manages offices, the answer {@see \Bitrix\StaffTrack\Access\OfficeCustody::isMember()} gives
 * one person at a time. A grant is not asked about.
 *
 * The assignments, the administrators of the portal and the heads and deputy heads of departments are read for
 * the whole set at once. Whether a person may edit the whole structure is asked one person at a time, so it is
 * asked last, of whoever is left, and no further than the caller needs.
 */
class OfficeSightResolver
{
	private const CHUNK_SIZE = 500;

	private OfficeEmployeeRepository $employeeRepository;
	private CustodyRoleGateway $custodyRoleGateway;
	private DepartmentAccess $departmentAccess;

	public function __construct(
		?OfficeEmployeeRepository $employeeRepository = null,
		?CustodyRoleGateway $custodyRoleGateway = null,
		?DepartmentAccess $departmentAccess = null,
	)
	{
		$this->employeeRepository = $employeeRepository ?? new OfficeEmployeeRepository();
		$this->custodyRoleGateway = $custodyRoleGateway ?? new CustodyRoleGateway();
		$this->departmentAccess = $departmentAccess ?? DepartmentAccess::getInstance();
	}

	/**
	 * @param int $officeId
	 * @param int[] $userIds
	 * @param int|null $stopAfterOthers once more people than this are found to see the staff only with a grant,
	 *     the rest are not asked about one by one, and the answer holds only the people found by then; null asks
	 *     about everybody
	 * @return int[] ascending
	 */
	public function findSeeingWithoutGrant(int $officeId, array $userIds, ?int $stopAfterOthers = null): array
	{
		$left = IdNormalizer::normalize($userIds);
		sort($left);

		$seeing = $this->findAssigned($officeId, $left);
		$left = array_values(array_diff($left, $seeing));

		if ($left !== [])
		{
			$admins = array_values(array_intersect($left, $this->getAdminIds()));
			$seeing = [...$seeing, ...$admins];
			$left = array_values(array_diff($left, $admins));
		}

		if ($left !== [])
		{
			$heads = array_values(array_intersect($left, $this->custodyRoleGateway->findHeadsAndDeputies($left)));
			$seeing = [...$seeing, ...$heads];
			$left = array_values(array_diff($left, $heads));

			$seeing = [...$seeing, ...$this->findStructureEditors($left, $stopAfterOthers)];
		}

		sort($seeing);

		return $seeing;
	}

	/**
	 * @return int[]
	 */
	protected function getAdminIds(): array
	{
		return IdNormalizer::normalize(DepartmentProvider::getAdminIds());
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	private function findAssigned(int $officeId, array $userIds): array
	{
		$assigned = [];

		foreach (array_chunk($userIds, self::CHUNK_SIZE) as $chunk)
		{
			foreach ($this->employeeRepository->getOfficeIdsByUserIds($chunk) as $userId => $assignedOfficeId)
			{
				if ($assignedOfficeId === $officeId)
				{
					$assigned[] = $userId;
				}
			}
		}

		return $assigned;
	}

	/**
	 * @param int[] $userIds ascending
	 * @return int[]
	 */
	private function findStructureEditors(array $userIds, ?int $stopAfterOthers): array
	{
		$editors = [];
		$others = 0;

		foreach ($userIds as $userId)
		{
			if ($this->departmentAccess->canEditAllDepartments($userId))
			{
				$editors[] = $userId;

				continue;
			}

			$others++;
			if ($stopAfterOthers !== null && $others > $stopAfterOthers)
			{
				break;
			}
		}

		return $editors;
	}
}
