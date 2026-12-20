<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\UnifiedLink;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Command\UnifiedLink\SetAccessCommand;
use Bitrix\Disk\Internal\Repository\UnifiedLinkAccessRepository;
use Bitrix\Disk\ProxyType;
use Bitrix\Main\Application;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;

/**
 * A file uploaded or created for an attachment lives in the folder of uploaded or created files of the author,
 * and by default its unified link lets every employee edit it. When the author forbids editing of the attachment,
 * the link of such a file is lowered to reading, otherwise it would give back the editing the attachment took away.
 * Files the author attached from elsewhere keep their link: it serves other places as well.
 */
final class AttachedFileEditRestriction
{
	public function applyTo(AttachedObject $attachedObject): Result
	{
		$result = new Result();
		if ($attachedObject->getAllowEdit())
		{
			return $result;
		}

		$file = $attachedObject->getFile();
		if (!$file instanceof File || !$this->isUploadedByAuthor($file, (int)$attachedObject->getCreatedBy()))
		{
			return $result;
		}

		$fileId = (int)$file->getId();
		$level = UnifiedLinkAccessRepository::getByObjectId($fileId)
			?? Configuration::getDefaultAccessLevelForObject($file)
		;
		if (!$level->canEdit())
		{
			return $result;
		}

		$result = (new SetAccessCommand(
			$fileId,
			UnifiedLinkAccessLevel::Read,
			(int)$attachedObject->getCreatedBy(),
		))->run();
		if (!$result->isSuccess())
		{
			Application::getInstance()->getExceptionHandler()->writeToLog(new SystemException(
				"Could not lower the unified link of file {$fileId} for attached object {$attachedObject->getId()}: "
				. implode('; ', $result->getErrorMessages()),
			));
		}

		return $result;
	}

	private function isUploadedByAuthor(File $file, int $authorId): bool
	{
		if ($authorId <= 0 || (int)$file->getId() !== (int)$file->getRealObjectId())
		{
			return false;
		}

		$storage = $file->getStorage();
		if (!$storage || !$storage->getProxyType() instanceof ProxyType\User)
		{
			return false;
		}

		if ((int)$storage->getEntityId() !== $authorId)
		{
			return false;
		}

		return in_array(
			$file->getParent()?->getCode(),
			[Folder::CODE_FOR_UPLOADED_FILES, Folder::CODE_FOR_CREATED_FILES],
			true,
		);
	}
}
