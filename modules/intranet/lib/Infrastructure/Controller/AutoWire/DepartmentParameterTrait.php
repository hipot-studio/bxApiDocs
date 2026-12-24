<?php

namespace Bitrix\Intranet\Infrastructure\Controller\AutoWire;

use Bitrix\Intranet\Entity\Collection\DepartmentCollection;
use Bitrix\Intranet\Entity\Department;
use Bitrix\Main\Engine\AutoWire\ExactParameter;
use Bitrix\Intranet\Integration;

trait DepartmentParameterTrait
{
	protected function createDepartmentCollectionParameter(bool $allowTeams = false): ExactParameter
	{
		return new ExactParameter(
			DepartmentCollection::class,
			'departmentCollection',
			function(string $className, ?array $departmentIds = null) use ($allowTeams): DepartmentCollection {
				$permission = Integration\HumanResources\PermissionInvitation::createByCurrentUser();
				if (!$departmentIds)
				{
					$departmentCollection = new DepartmentCollection();
					if($department = $permission->findFirstPossibleAvailableDepartment())
					{
						$departmentCollection->add($department);
					}

					return $departmentCollection;
				}
				$departmentCollection = (new Integration\HumanResources\Department())->getByIds($departmentIds, $allowTeams);

				return $departmentCollection->filter(function (Department $department) use ($permission): bool {
					return $permission->canInviteToDepartment($department);
				});
			},
		);
	}
}
