<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Integration\Disk\Service;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Main\Loader;

/**
 * Copies attachments of any entity into the storage of a user and removes the copies that were never attached.
 */
class AttachmentCloneService
{
	public function __construct(
		private readonly FileIdService $fileIdService,
	)
	{
	}

	/**
	 * Attached files are copied to the storage of the given user, values that already are new file markers
	 * are passed through unchanged. An attachment the user may not read is skipped silently and gets no marker,
	 * while a failure of the disk module is reported by the result, together with the clones already made.
	 *
	 * @param array<int|string, int|string> $attachments Attached object ids and new file markers (n1, n23, ...).
	 * @param int $userId Owner of the copies, has to be a real user: the disk module rejects a non-positive id.
	 */
	public function cloneAttachments(array $attachments, int $userId): AttachmentCloneResult
	{
		if (empty($attachments) || !Loader::includeModule('disk'))
		{
			return new AttachmentCloneResult([], [], false);
		}

		[$attachedIds, $markers] = $this->fileIdService->separateIdsByType($this->dropEmpty($attachments));

		$passedThrough = array_combine($markers, $markers);

		if (empty($attachedIds))
		{
			return new AttachmentCloneResult($passedThrough, [], false);
		}

		$userFieldManager = Driver::getInstance()->getUserFieldManager();
		$clones = $userFieldManager->cloneUfValuesFromAttachedObject($attachedIds, $userId);

		// the manager clears its errors on entry, so anything left there belongs to this call
		$failed = $clones === null || !empty($userFieldManager->getErrors());

		return new AttachmentCloneResult(
			array_replace($passedThrough, $clones ?? []),
			array_values($clones ?? []),
			$failed,
		);
	}

	/**
	 * Deletes the files created by cloneAttachments(). Anything but a new file marker is left alone,
	 * so an identifier of a file that is already attached somewhere is never deleted by accident.
	 *
	 * @param array<int|string, int|string> $markers New file markers (n1, n23, ...).
	 */
	public function deleteClones(array $markers, int $userId): void
	{
		if (empty($markers) || !Loader::includeModule('disk'))
		{
			return;
		}

		foreach ($markers as $marker)
		{
			[$type, $fileId] = FileUserType::detectType($marker);

			if ($type !== FileUserType::TYPE_NEW_OBJECT)
			{
				continue;
			}

			$file = File::loadById($fileId);

			if (!$file)
			{
				continue;
			}

			$securityContext = $file->getStorage()->getSecurityContext($userId);

			if (!$file->canDelete($securityContext))
			{
				continue;
			}

			$file->delete($userId);
		}
	}

	/**
	 * @param array<int|string, int|string> $attachments
	 *
	 * @return array<int, int|string>
	 */
	private function dropEmpty(array $attachments): array
	{
		return array_values(
			array_filter($attachments, static fn (mixed $attachment): bool => (string)$attachment !== ''),
		);
	}
}
