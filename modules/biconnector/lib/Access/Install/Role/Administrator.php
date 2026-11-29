<?php

namespace Bitrix\BIConnector\Access\Install\Role;

use Bitrix\BIConnector\Access\Permission\PermissionDictionary;
use Bitrix\Main\UserGroupTable;
use Bitrix\Main\Loader;

class Administrator extends Base
{
	public function getPermissions(): array
	{
		return [
			PermissionDictionary::BIC_ACCESS,
			PermissionDictionary::BIC_SETTINGS_ACCESS,
			PermissionDictionary::BIC_SETTINGS_EDIT_RIGHTS,
			PermissionDictionary::BIC_SECTION_EDIT_DASHBOARD_RIGHTS,
			PermissionDictionary::BIC_SETTINGS_EDIT_TABLE_RIGHTS,
			PermissionDictionary::BIC_SETTINGS_EDIT_SOURCE_RIGHTS,
			PermissionDictionary::BIC_EXTERNAL_DATA_ADD,
			PermissionDictionary::BIC_DASHBOARD_SHARE,
			PermissionDictionary::BIC_SHARE_CONTROL,
		];
	}

	public function getDefaultGroupPermissions(): array
	{
		return [];
	}

	protected function getRelationUserGroups(): array
	{
		if (!Loader::includeModule('bitrix24'))
		{
			return [];
		}

		$groups = [];
		$adminGroups = UserGroupTable::getList([
			'filter' => [
				'=GROUP_ID' => 1,
			],
			'select' => ['USER_ID'],
		]);

		while ($adminRelations = $adminGroups->fetch())
		{
			$groups[] = "U{$adminRelations['USER_ID']}";
		}

		return $groups;
	}
}
