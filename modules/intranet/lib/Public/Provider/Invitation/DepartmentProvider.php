<?php

namespace Bitrix\Intranet\Public\Provider\Invitation;

use Bitrix\Intranet\Entity\Collection\DepartmentCollection;
use Bitrix\Intranet\Entity\Department;
use Bitrix\Intranet\Internal\Exception\PortalSetupIncompleteException;
use Bitrix\Intranet\Integration\HumanResources\PermissionInvitation;
use Bitrix\Intranet\Service\ServiceContainer;

class DepartmentProvider
{
	public function getSelectorData(
		?array $departmentIds = null,
	): array
	{
		$rootDepartment = $this->getInvitationRootDepartment();
		$companyRootDepartment = $this->getCompanyRootDepartment();
		$departmentCollection = $this->getSelectedDepartments($departmentIds);

		if (
			is_array($departmentIds)
			&& $departmentIds !== []
			&& $departmentCollection->empty()
			&& $rootDepartment !== null
		)
		{
			$departmentCollection = new DepartmentCollection($rootDepartment);
		}

		$departmentList = [];
		foreach ($departmentCollection as $department)
		{
			$departmentList[] = $this->buildDepartment($department);
		}

		return [
			'rootDepartment' => $rootDepartment !== null ? $this->buildDepartment($rootDepartment) : null,
			'companyRootDepartment' => $companyRootDepartment !== null
				? $this->buildDepartment($companyRootDepartment)
				: null,
			'departmentList' => $departmentList,
		];
	}

	private function getSelectedDepartments(
		?array $departmentIds,
	): DepartmentCollection
	{
		if (!is_array($departmentIds) || $departmentIds === [])
		{
			return new DepartmentCollection();
		}

		$permission = PermissionInvitation::createByCurrentUser();

		return ServiceContainer::getInstance()
			->hrDepartmentRepository()
			->findAllByIds($departmentIds)
			->filter(static function (Department $department) use ($permission): bool {
				return $permission->canInviteToDepartment($department);
			})
		;
	}

	private function getInvitationRootDepartment(): ?Department
	{
		try
		{
			return PermissionInvitation::createByCurrentUser()
				->findFirstPossibleAvailableDepartment()
			;
		}
		catch (PortalSetupIncompleteException)
		{
			return null;
		}
	}

	private function getCompanyRootDepartment(): ?Department
	{
		return ServiceContainer::getInstance()
			->hrDepartmentRepository()
			->getRootDepartment()
		;
	}

	private function buildDepartment(Department $department): array
	{
		return [
			'id' => $department->getId(),
			'name' => $department->getName(),
			'accessCode' => $department->getAccessCode(),
		];
	}
}
