<?php

namespace Bitrix\Tasks\Access\Permission;

use Bitrix\Main\Access\Permission\PermissionDictionary as MainPermissionDictionary;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Integration\HumanResources\Repository\StructureRepositoryInterface;

/**
 * Access list of a template reduced to a comparable form. Both write paths accept the list as a plain
 * template field, in two different shapes, so a change can only be told from a repeat after normalization.
 */
class TemplatePermissionSet
{
	public const ALLOWED_PERMISSIONS = [
		PermissionDictionary::TEMPLATE_VIEW,
		PermissionDictionary::TEMPLATE_FULL,
	];

	public static function isAllowedPermission($permissionId): bool
	{
		if (!is_numeric($permissionId))
		{
			return false;
		}

		return in_array((int)$permissionId, self::ALLOWED_PERMISSIONS, true);
	}

	public static function normalize(array $permissions): array
	{
		$entries = [];

		foreach ($permissions as $permission)
		{
			if (!is_array($permission))
			{
				continue;
			}

			$permissionId = $permission['PERMISSION_ID'] ?? null;
			if ($permissionId === null || !is_numeric($permissionId))
			{
				continue;
			}

			$accessCode = self::resolveAccessCode($permission['ACCESS_CODE'] ?? $permission['GROUP_CODE'] ?? null);
			if ($accessCode === null)
			{
				continue;
			}

			$value = array_key_exists('VALUE', $permission) && $permission['VALUE'] !== null
				? (int)$permission['VALUE']
				: MainPermissionDictionary::VALUE_YES;

			$entries[$accessCode . ':' . (int)$permissionId . ':' . $value] = [$accessCode, (int)$permissionId, $value];
		}

		// The widget keeps only FULL of a code that also stores a positive VIEW, so a positive VIEW
		// covered by a positive FULL of the same code carries no access of its own and is not a change.
		$fullCodes = [];
		foreach ($entries as [$accessCode, $permissionId, $value])
		{
			if ($permissionId === PermissionDictionary::TEMPLATE_FULL && $value === MainPermissionDictionary::VALUE_YES)
			{
				$fullCodes[$accessCode] = true;
			}
		}

		$result = [];
		foreach ($entries as $key => [$accessCode, $permissionId, $value])
		{
			if (
				$permissionId === PermissionDictionary::TEMPLATE_VIEW
				&& $value === MainPermissionDictionary::VALUE_YES
				&& isset($fullCodes[$accessCode])
			)
			{
				continue;
			}

			$result[] = $key;
		}

		sort($result);

		return $result;
	}

	public static function getStored(int $templateId): array
	{
		if ($templateId <= 0)
		{
			return [];
		}

		$rows = TasksTemplatePermissionTable::query()
			->addSelect('ACCESS_CODE')
			->addSelect('PERMISSION_ID')
			->addSelect('VALUE')
			->where('TEMPLATE_ID', $templateId)
			->exec()
			->fetchAll()
		;

		return self::normalize($rows);
	}

	public static function isSameAsStored(array $permissions, int $templateId): bool
	{
		return self::normalize($permissions) === self::getStored($templateId);
	}

	/**
	 * The special code of the whole company is stored expanded, so the same list sent twice
	 * has to reduce to the same codes.
	 */
	private static function resolveAccessCode($accessCode): ?string
	{
		if (!is_string($accessCode) || $accessCode === '')
		{
			return null;
		}

		if ($accessCode !== 'UA')
		{
			return $accessCode;
		}

		$mainDepartment = Container::getInstance()->get(StructureRepositoryInterface::class)->getMainDepartment();
		if ($mainDepartment?->accessCode === null)
		{
			return null;
		}

		return str_replace('D', 'DR', $mainDepartment->accessCode);
	}
}
