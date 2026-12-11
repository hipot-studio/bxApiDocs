<?php

declare(strict_types=1);

namespace Bitrix\Crm\Integration\UI\RichTextFile\Disk;

use Bitrix\Disk\AttachedObject;

final class DiskAttachmentDetacher
{
	public function detach(AttachedObject $attached): bool
	{
		if ($attached->getVersionId())
		{
			return false;
		}

		$file = $attached->getFile();
		$parent = $file?->getParent();
		if ($file === null || $parent === null)
		{
			return false;
		}
		$storage = $file->getStorage();
		if (
			$storage !== null
			&& PrivateStorage::isOwnStorage($storage)
			&& !DiskAbandonedUploadCleanupAgent::schedule(
				(int)$file->getId(), (int)$file->getFileId(), (int)$file->getCreatedBy(),
			)
		)
		{
			return false;
		}

		return $attached->delete();
	}
}
