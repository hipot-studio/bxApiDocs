<?php

namespace Bitrix\Crm\Integration\Disk;

use Bitrix\Crm\Item;
use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Disk\Uf\StubConnector;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class PersonPhotoConnector extends StubConnector
{
	/**
	 * Attaches a new photo to a server-resolved owner. The caller owns the item operation and its locks.
	 *
	 * @param Item $owner
	 * @param int $diskFileId
	 * @return Result Success data: array{attachedObjectId:int}
	 */
	public static function connect(Item $owner, int $diskFileId): Result
	{
		if ($owner->getId() <= 0 || !\CCrmOwnerType::isPossibleDynamicTypeId($owner->getEntityTypeId()))
		{
			return self::error('PHOTO_OWNER_CONFLICT');
		}
		$file = $diskFileId > 0 ? File::loadById($diskFileId) : null;
		if ($file === null || !HiddenStorage::isPersonPhotoFile($file) || !self::hasDiskFile($file))
		{
			return self::error('PHOTO_FILE_NOT_ALLOWED');
		}
		$attachments = AttachedObject::getModelList([
			'filter' => ['=OBJECT_ID' => $diskFileId],
			'limit' => 2,
		]);
		if ($attachments !== [])
		{
			return self::error('PHOTO_OWNER_CONFLICT');
		}
		$errors = new ErrorCollection();
		$attached = AttachedObject::add([
			'OBJECT_ID' => $diskFileId,
			'ENTITY_ID' => $owner->getId(),
			'ENTITY_TYPE' => self::class,
			'MODULE_ID' => 'crm',
			'IS_EDITABLE' => false,
			'ALLOW_EDIT' => false,
			'ALLOW_AUTO_COMMENT' => false,
			'CREATED_BY' => 0,
			'OWNER_PARAMETERS' => [
				'categoryId' => (int)$owner->getCategoryId(),
				'entityTypeId' => $owner->getEntityTypeId(),
			],
		], $errors);
		if (!$attached instanceof AttachedObject)
		{
			return self::error('PHOTO_STORAGE_FAILED');
		}

		return (new Result())->setData(['attachedObjectId' => (int)$attached->getId()]);
	}

	public function canRead($userId): bool
	{
		// The owner-bound read gate is installed separately; never inherit the storage author fallback.
		return false;
	}

	public function canUpdate($userId): bool
	{
		return false;
	}

	private static function hasDiskFile(File $file): bool
	{
		$row = \CFile::GetFileArray((int)$file->getFileId());

		return is_array($row) && ($row['MODULE_ID'] ?? null) === 'disk';
	}

	private static function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
