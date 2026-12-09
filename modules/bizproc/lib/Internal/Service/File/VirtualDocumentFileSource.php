<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\File;

use Bitrix\Main\Loader;

/**
 * Files of a field of a virtual document (CBPVirtualDocument), read with the "read" permission of the
 * workflows of the document for the current user.
 */
class VirtualDocumentFileSource
{
	public function isFileField(int $iblockId, string $fieldName): bool
	{
		if ($iblockId <= 0 || $fieldName === '' || !Loader::includeModule('iblock'))
		{
			return false;
		}

		$fields = \CBPVirtualDocument::GetDocumentFields('type_' . $iblockId);

		return isset($fields[$fieldName]) && ($fields[$fieldName]['BaseType'] ?? null) === 'file';
	}

	/**
	 * @return array|null values of the field; null when there is no such document or the current user has no
	 *   "read" permission on it
	 */
	public function findFileIds(int $bpId, int $iblockId, string $fieldName): ?array
	{
		if ($bpId <= 0 || $iblockId <= 0 || $fieldName === '' || !Loader::includeModule('iblock'))
		{
			return null;
		}

		[$records] = \CBPVirtualDocument::GetList(
			[],
			['ID' => $bpId, 'IBLOCK_ID' => $iblockId, 'CHECK_BP_VIRTUAL_PERMISSIONS' => 'read'],
			false,
			false,
			[$fieldName]
		);

		$row = $records->fetch();
		if (!$row)
		{
			return null;
		}

		return (array)($row[$fieldName] ?? []);
	}
}
