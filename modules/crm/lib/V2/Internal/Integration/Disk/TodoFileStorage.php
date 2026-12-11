<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Integration\Disk;

use Bitrix\Crm\FileUploader\TodoActivityUploaderController;
use Bitrix\Crm\Integration\Disk\HiddenStorage;
use Bitrix\Crm\Integration\UI\FileUploader;
use Bitrix\Crm\Service\Container;
use Bitrix\Disk\File;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;

/**
 * The files of a to-do in the hidden storage of the Disk, the way the legacy editor keeps them
 * ({@see \Bitrix\Crm\Activity\Provider\ToDo\FileUploader\Uploader}): an uploaded file becomes an element of the
 * folder of activities of the owner, and the element is what the activity is bound to.
 *
 * Not final: the availability of the Disk is the seam of a test, as in {@see ActivityStorageElements}.
 *
 * @internal
 */
class TodoFileStorage
{
	public const ERROR_DISK_UNAVAILABLE = 'CRM_TODO_FILE_DISK_UNAVAILABLE';
	public const ERROR_UPLOAD_NOT_FOUND = 'CRM_TODO_FILE_UPLOAD_NOT_FOUND';
	public const ERROR_NOT_STORED = 'CRM_TODO_FILE_NOT_STORED';

	private const MODULE_ID = 'disk';

	/**
	 * Moves the uploaded files into the hidden storage.
	 *
	 * A token must be one the uploader issued for this owner and activity: a token issued for another one, an
	 * expired one, or one already used resolves to no file, and the whole store fails without storing any.
	 *
	 * @param string[] $uploadTokens
	 * @return Result data `ids` - the new elements of the storage, int[].
	 */
	public function store(int $ownerTypeId, int $ownerId, ?int $activityId, array $uploadTokens): Result
	{
		$result = new Result();

		if (!$this->isDiskAvailable() || !Loader::includeModule('ui'))
		{
			return $result->addError(new Error('The Disk module is required', self::ERROR_DISK_UNAVAILABLE));
		}

		$tokens = array_values(array_unique(array_filter(array_map('strval', $uploadTokens))));
		if ($tokens === [])
		{
			return $result->setData(['ids' => []]);
		}

		$uploader = new FileUploader(new TodoActivityUploaderController([
			'entityTypeId' => $ownerTypeId,
			'entityId' => $ownerId,
			'activityId' => $activityId,
		]));

		$fileIds = array_values(array_map('intval', $uploader->getPendingFiles($tokens)));
		if (count($fileIds) !== count($tokens))
		{
			return $result->addError(new Error('An uploaded file is not found', self::ERROR_UPLOAD_NOT_FOUND));
		}

		$files = $this->hiddenStorage($ownerTypeId, $ownerId)
			->addFilesToFolder($fileIds, HiddenStorage::FOLDER_CODE_ACTIVITY)
		;
		$ids = array_values(array_map(static fn(File $file): int => (int)$file->getId(), $files));
		if (count($ids) !== count($fileIds))
		{
			$this->discard($ownerTypeId, $ownerId, $ids);

			return $result->addError(new Error('An uploaded file was not stored', self::ERROR_NOT_STORED));
		}

		$uploader->makePersistentFiles($tokens);

		return $result->setData(['ids' => $ids]);
	}

	/**
	 * Removes elements of the storage: the new ones of a write that failed, the old ones a write took off.
	 * An element that could not be removed is written to the log and left behind: the write is done already.
	 *
	 * @param int[] $ids
	 */
	public function discard(int $ownerTypeId, int $ownerId, array $ids): void
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if ($ids === [] || !$this->isDiskAvailable())
		{
			return;
		}

		$deleted = array_map('intval', $this->hiddenStorage($ownerTypeId, $ownerId)->deleteFiles($ids));
		$left = array_values(array_diff($ids, $deleted));
		if ($left !== [])
		{
			Container::getInstance()->getLogger('Activity')->warning(
				'Files of a to-do were not removed from the hidden storage',
				['ownerTypeId' => $ownerTypeId, 'ownerId' => $ownerId, 'ids' => $left],
			);
		}
	}

	protected function isDiskAvailable(): bool
	{
		return Loader::includeModule(self::MODULE_ID);
	}

	private function hiddenStorage(int $ownerTypeId, int $ownerId): HiddenStorage
	{
		return (new HiddenStorage())->setSecurityContextOptions([
			'entityTypeId' => $ownerTypeId,
			'entityId' => $ownerId,
		]);
	}
}
