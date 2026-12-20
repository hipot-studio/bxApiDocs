<?php

declare(strict_types=1);

namespace Bitrix\Im\V2\Integration\AI\Dictation;

use Bitrix\Disk\File;
use Bitrix\Disk\SystemUser;
use Bitrix\Im\Model\FileTemporaryTable;
use Bitrix\Im\V2\Link\File\TemporaryFileService;
use Bitrix\Im\V2\Result;
use Bitrix\Im\V2\Service\FileService;
use Bitrix\Main\Loader;
use Bitrix\Main\UuidGenerator;

/**
 * The record lives only until the engine answers: it goes to the folder of recorded files of the
 * author and never to the folder of the chat, so the list of chat files does not show it whatever
 * the state of the migration of file links is - while the migration is on its way that list is read
 * from the folder of the chat on the disk. The registry row is what the sweep of TemporaryFileService
 * takes the record by when no answer ever comes.
 */
class DictationStorage
{
	private FileService $fileService;

	public function __construct(?FileService $fileService = null)
	{
		$this->fileService = $fileService ?? new FileService();
	}

	/**
	 * @return Result result: ['diskFileId' => int, 'fileId' => int] - the disk file and the portal
	 *         file behind it, the one the engine is given the address of.
	 */
	public function store(int $userId, string $content): Result
	{
		$result = new Result();

		if ($content === '')
		{
			return $result->addError(new DictationError(DictationError::EMPTY_RECORD));
		}

		$uploadResult = $this->fileService->uploadContentToRecordedFiles(
			$userId,
			$this->generateFileName(),
			$content,
		);

		$diskFile = $uploadResult->isSuccess() ? ($uploadResult->getData()['fileModel'] ?? null) : null;
		if (!$diskFile instanceof File)
		{
			return $result->addError(new DictationError(DictationError::STORAGE_FAILED));
		}

		$diskFileId = (int)$diskFile->getId();

		$registerResult = FileTemporaryTable::add([
			'DISK_FILE_ID' => $diskFileId,
			'SOURCE' => TemporaryFileService::DICTATION_SOURCE,
		]);

		if (!$registerResult->isSuccess())
		{
			$this->drop($diskFileId);

			return $result->addError(new DictationError(DictationError::STORAGE_FAILED));
		}

		return $result->setResult([
			'diskFileId' => $diskFileId,
			'fileId' => (int)$diskFile->getFileId(),
		]);
	}

	/**
	 * The file goes before its row, and the row goes only if the file did: a row left without its
	 * file is swept again, a file left without its row stays on the portal forever.
	 */
	public function drop(int $diskFileId): void
	{
		if ($diskFileId <= 0)
		{
			return;
		}

		if (Loader::includeModule('disk'))
		{
			if (File::loadById($diskFileId)?->delete(SystemUser::SYSTEM_USER_ID) === false)
			{
				return;
			}
		}

		FileTemporaryTable::deleteByFilter(['=DISK_FILE_ID' => $diskFileId]);
	}

	private function generateFileName(): string
	{
		return 'dictation-' . UuidGenerator::generateV4() . '.m4a';
	}
}
