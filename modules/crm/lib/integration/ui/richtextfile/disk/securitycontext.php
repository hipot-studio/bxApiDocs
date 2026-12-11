<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\Security\SecurityContext as DiskSecurityContext;
use Bitrix\Disk\File;
use Bitrix\Disk\Storage;
use Closure;

final class SecurityContext extends DiskSecurityContext
{
	private ?int $uploadFolderId = null;

	public function withUploadFolder(int $folderId, Closure $upload): mixed
	{
		if ($folderId < 1 || $this->uploadFolderId !== null)
		{
			throw new \InvalidArgumentException('A single verified upload folder is required.');
		}

		$this->uploadFolderId = $folderId;
		try
		{
			return $upload();
		}
		finally
		{
			$this->uploadFolderId = null;
		}
	}

	public function canAdd($targetId): bool
	{
		return $this->uploadFolderId !== null
			&& (is_int($targetId) || is_string($targetId))
			&& (string)$targetId === (string)$this->uploadFolderId
		;
	}

	public function canChangeRights($objectId): bool
	{
		return false;
	}

	public function canChangeSettings($objectId): bool
	{
		return false;
	}

	public function canCreateWorkflow($objectId): bool
	{
		return false;
	}

	public function canDelete($objectId): bool
	{
		return false;
	}

	public function canMarkDeleted($objectId): bool
	{
		if ((int)$this->getUserId() < 1 || (int)$objectId < 1)
		{
			return false;
		}

		$file = File::loadById((int)$objectId);

		return $file instanceof File
			&& !$file->isDeleted()
			&& (int)$file->getCreatedBy() === (int)$this->getUserId()
			&& (int)$file->countAttachedObjects() === 0
			&& $file->getStorage() instanceof Storage
			&& PrivateStorage::isOwnStorage($file->getStorage())
		;
	}

	public function canMove($objectId, $targetId): bool
	{
		return false;
	}

	public function canRead($objectId): bool
	{
		return false;
	}

	public function canRename($objectId): bool
	{
		return false;
	}

	public function canRestore($objectId): bool
	{
		return false;
	}

	public function canShare($objectId): bool
	{
		return false;
	}

	public function canUpdate($objectId): bool
	{
		return false;
	}

	public function canStartBizProc($objectId): bool
	{
		return false;
	}

	public function getSqlExpressionForList($columnObjectId, $columnCreatedBy): string
	{
		return '1 = 0';
	}
}
