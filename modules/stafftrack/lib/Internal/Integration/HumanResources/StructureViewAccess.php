<?php

namespace Bitrix\StaffTrack\Internal\Integration\HumanResources;

use Bitrix\HumanResources\Access\Permission\PermissionVariablesDictionary;
use Bitrix\HumanResources\Service\Access\Structure\StructureAccessService;
use Bitrix\HumanResources\Type\StructureAction;
use Bitrix\Main\Loader;

class StructureViewAccess
{
	public function canView(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		try
		{
			if (!Loader::includeModule('humanresources'))
			{
				return false;
			}

			return $this->getViewPermissionLevel($userId) === PermissionVariablesDictionary::VARIABLE_ALL;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	protected function getViewPermissionLevel(int $userId): ?int
	{
		return (new StructureAccessService($userId))
			->setAction(StructureAction::ViewAction)
			->getPermissionValue()
			->getFirst()
			?->value
		;
	}
}
