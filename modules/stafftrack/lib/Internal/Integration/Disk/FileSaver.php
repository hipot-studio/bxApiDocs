<?php

namespace Bitrix\StaffTrack\Internal\Integration\Disk;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Uf\FileUserType;
use Bitrix\Disk\Ui\Text;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\Main\UI\Viewer\PreviewManager;
use Bitrix\UI\FileUploader\Configuration;
use Bitrix\UI\FileUploader\PendingFileCollection;
use Bitrix\UI\FileUploader\Uploader;
use CFile;

/** @phpstan-type PreparedPoster array{fileId: int, validation: Result} */
class FileSaver
{
	/**
	 * @param array $fileIds
	 * @return int[]
	 */
	public static function normalizeFileIds(array $fileIds): array
	{
		return array_values(array_filter(
			array_map(static function($id): int {
				$id = (string)$id;
				if (mb_substr($id, 0, 1) === FileUserType::NEW_FILE_PREFIX)
				{
					$id = mb_substr($id, 1);
				}

				return (int)$id;
			}, $fileIds),
			static fn(int $id) => $id > 0,
		));
	}

	/** @return list<int>|null */
	public function verifyDirectFiles(array $directIds, int $actorId): ?array
	{
		$ids = [];
		foreach ($directIds as $value)
		{
			if (!is_int($value) && !is_string($value))
			{
				return null;
			}

			$value = (string)$value;
			$prefix = FileUserType::NEW_FILE_PREFIX;
			if (str_starts_with($value, $prefix))
			{
				$value = substr($value, strlen($prefix));
			}

			$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if ($id === false)
			{
				return null;
			}

			$file = File::loadById($id);
			$storage = $file?->getStorage();
			if ($file === null || $file->isDeleted() || $storage === null)
			{
				return null;
			}

			$securityContext = $storage->getSecurityContext($actorId);
			if (!$file->canRead($securityContext) || !$file->canShare($securityContext))
			{
				return null;
			}

			$original = $file->getRealObject();
			if (
				!$original instanceof File
				|| $original->isDeleted()
				|| $original->isLink()
				|| (int)$original->getFileId() <= 0
			)
			{
				return null;
			}

			$downloadContext = $original === $file
				? $securityContext
				: $original->getStorage()?->getSecurityContext($actorId)
			;
			if ($downloadContext === null || !$original->canDownload($downloadContext))
			{
				return null;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	public function saveUploadedFiles(UploadedFileSet $fileSet, int $userId): Result
	{
		$result = new Result();

		if (!Loader::includeModule('ui'))
		{
			return $result->addError(new Error('Module "ui" is not installed'));
		}

		$controller = new CheckInUploadController([]);
		$uploader = new Uploader($controller);
		$pendingFiles = $uploader->getPendingFiles($fileSet->getAllTokens());

		$attachmentFileIds = $this->resolveFileIds($pendingFiles, $fileSet->getAttachmentTokens());
		if (empty($attachmentFileIds))
		{
			return $result->setData(['fileIds' => []]);
		}

		$folderResult = $this->resolveFolder($userId);
		if (!$folderResult->isSuccess())
		{
			return $result->addErrors($folderResult->getErrors());
		}

		$folder = $folderResult->getData()['folder'];
		$diskFiles = $this->addFilesToFolder($folder, array_values($attachmentFileIds), $userId);
		$this->attachPosters(
			$fileSet,
			$pendingFiles,
			array_keys($attachmentFileIds),
			$diskFiles,
			$controller->getConfiguration(),
		);
		$this->makePersistent($pendingFiles, $fileSet->getAttachmentTokens());

		return $result->setData([
			'fileIds' => array_map(static fn(File $diskFile): int => $diskFile->getId(), array_values($diskFiles)),
		]);
	}

	/**
	 * @param list<int> $fileIds b_file IDs, in attachment order, with their ready upload rows locked by the caller
	 * @param array<int, PreparedPoster> $posters keyed by the attachment b_file ID
	 */
	public function stageReadyFiles(
		array $fileIds,
		int $userId,
		array $posters,
	): Result
	{
		$result = new Result();
		if ($fileIds === [])
		{
			return $result->setData(['fileIds' => []]);
		}

		$folderResult = $this->resolveFolder($userId);
		if (!$folderResult->isSuccess())
		{
			return $folderResult;
		}

		$folder = $folderResult->getData()['folder'];
		$existing = File::getModelList([
			'filter' => [
				'=PARENT_ID' => $folder->getId(),
				'=CREATED_BY' => $userId,
				'@FILE_ID' => $fileIds,
			],
			'order' => ['ID' => 'ASC'],
		]);
		$diskFileByFileId = [];
		foreach ($existing as $diskFile)
		{
			if (!$diskFile->isDeleted())
			{
				$diskFileByFileId[(int)$diskFile->getFileId()] ??= $diskFile;
			}
		}

		$diskIds = [];
		foreach ($fileIds as $fileId)
		{
			if (!isset($diskFileByFileId[$fileId]))
			{
				$diskFile = $this->addFilesToFolder($folder, [$fileId], $userId)[0] ?? null;
				if ($diskFile === null)
				{
					return $result->addError(new Error('Could not save check-in attachment'));
				}

				$diskFileByFileId[$fileId] = $diskFile;
			}

			$diskIds[] = (int)$diskFileByFileId[$fileId]->getId();
		}

		foreach ($posters as $fileId => $poster)
		{
			$diskFile = $diskFileByFileId[$fileId];
			if (CFile::isImage($diskFile->getName()))
			{
				continue;
			}

			$validation = $poster['validation'];
			if (!$validation->isSuccess())
			{
				$this->logPosterFailure($diskFile, implode('; ', $validation->getErrorMessages()));

				continue;
			}

			$source = CFile::GetByID($poster['fileId'], true)->Fetch();
			if (!$source)
			{
				return $result->addError(new Error('Could not read the check-in video preview'));
			}

			$previewData = $validation->getData();
			// Duplicate the normalized b_file reference without writing a new physical file.
			$previewId = self::duplicateStoredFile([
				'MODULE_ID' => 'main',
				'CONTENT_TYPE' => $previewData['type'],
				'ORIGINAL_NAME' => $previewData['name'],
			] + $source);
			if ($previewId === null || !(new PreviewManager())->setPreviewImageId($fileId, $previewId)->isSuccess())
			{
				return $result->addError(new Error('Could not link the check-in video preview'));
			}
		}

		return $result->setData(['fileIds' => $diskIds]);
	}

	public function validateReadyPoster(int $fileId, Configuration $configuration): Result
	{
		$validated = $this->resolvePosterFileData($fileId, $configuration);
		if (!$validated->isSuccess())
		{
			return $validated;
		}

		$fileData = $validated->getData()['fileData'];

		return $validated->setData(['name' => $fileData['name'], 'type' => $fileData['type']]);
	}

	/** Duplicates the already resolved b_file version, even if it is no longer the current file. */
	public static function duplicateStoredFile(array $file): ?int
	{
		$copyId = (int)CFile::DoInsert(['FILE_HASH' => ''] + $file);
		if ($copyId <= 0)
		{
			return null;
		}

		CFile::AddDuplicate((int)$file['ID'], $copyId);
		CFile::CleanCache($copyId);

		return $copyId;
	}

	/**
	 * @param string[] $tokens
	 * @return array<string, int>
	 */
	private function resolveFileIds(PendingFileCollection $pendingFiles, array $tokens): array
	{
		$fileIds = [];
		foreach ($tokens as $token)
		{
			$fileId = $pendingFiles->get($token)?->getFileId();
			if ($fileId !== null)
			{
				$fileIds[$token] = $fileId;
			}
		}

		return $fileIds;
	}

	/**
	 * @param string[] $attachmentTokens
	 * @param array<int, File> $diskFiles
	 */
	private function attachPosters(
		UploadedFileSet $fileSet,
		PendingFileCollection $pendingFiles,
		array $attachmentTokens,
		array $diskFiles,
		Configuration $configuration,
	): void
	{
		foreach ($attachmentTokens as $position => $token)
		{
			$diskFile = $diskFiles[$position] ?? null;
			$posterToken = $fileSet->getPosterTokenFor((string)$token);
			if ($diskFile === null || $posterToken === null)
			{
				continue;
			}

			if (CFile::isImage($diskFile->getName()))
			{
				continue;
			}

			$posterResult = $this->resolvePosterFileData($pendingFiles->get($posterToken)?->getFileId(), $configuration);
			if (!$posterResult->isSuccess())
			{
				$this->logPosterFailure($diskFile, implode('; ', $posterResult->getErrorMessages()));

				continue;
			}

			$this->attachPoster($diskFile, $posterResult->getData()['fileData']);
		}
	}

	private function resolvePosterFileData(
		?int $posterFileId,
		Configuration $configuration,
	): Result
	{
		$result = new Result();
		if ($posterFileId === null)
		{
			return $result->addError(new Error('the uploaded poster is gone'));
		}

		$posterFileData = CFile::makeFileArray($posterFileId);
		if (!is_array($posterFileData) || empty($posterFileData['tmp_name']))
		{
			return $result->addError(new Error('the uploaded poster holds no readable file'));
		}

		return $this->normalizeImageFileData($posterFileData, $configuration);
	}

	private function normalizeImageFileData(array $fileData, Configuration $configuration): Result
	{
		$result = new Result();

		$imageInfo = @getimagesize($fileData['tmp_name']);
		if (!is_array($imageInfo) || empty($imageInfo[2]))
		{
			return $result->addError(new Error('the uploaded poster holds no image'));
		}

		$extension = image_type_to_extension($imageInfo[2], false);
		$mimeType = image_type_to_mime_type($imageInfo[2]);
		if ($extension === false || !$this->isImageTypeAcceptedByPortal($extension, $mimeType))
		{
			return $result->addError(new Error('the image type of the uploaded poster is not accepted'));
		}

		if (!$this->isImageWithinUploadLimits($imageInfo, (int)($fileData['size'] ?? 0), $configuration))
		{
			return $result->addError(
				new Error('the uploaded poster is outside the image limits of the uploader'),
			);
		}

		$baseName = pathinfo((string)($fileData['name'] ?? ''), PATHINFO_FILENAME);

		$fileData['name'] = ($baseName === '' ? 'poster' : $baseName) . '.' . $extension;
		$fileData['type'] = $mimeType;

		return $result->setData(['fileData' => $fileData]);
	}

	private function isImageTypeAcceptedByPortal(string $extension, string $mimeType): bool
	{
		return CFile::isImage('poster.' . $extension, $mimeType);
	}

	private function isImageWithinUploadLimits(array $imageInfo, int $size, Configuration $configuration): bool
	{
		$imageMaxFileSize = $configuration->getImageMaxFileSize();
		if ($imageMaxFileSize !== null && $size > $imageMaxFileSize)
		{
			return false;
		}

		$width = (int)$imageInfo[0];
		$height = (int)$imageInfo[1];

		return $size >= $configuration->getImageMinFileSize()
			&& $width >= $configuration->getImageMinWidth()
			&& $height >= $configuration->getImageMinHeight()
			&& $width <= $configuration->getImageMaxWidth()
			&& $height <= $configuration->getImageMaxHeight()
		;
	}

	private function attachPoster(File $diskFile, array $posterFileData): void
	{
		try
		{
			$attachResult = $diskFile->attachImagePreview($posterFileData);
			if (!$attachResult->isSuccess())
			{
				$this->logPosterFailure($diskFile, implode('; ', $attachResult->getErrorMessages()));
			}
		}
		catch (\Throwable $e)
		{
			$this->logPosterFailure($diskFile, $e::class . ': ' . $e->getMessage());
		}
	}

	private function logPosterFailure(File $diskFile, string $reason): void
	{
		AddMessage2Log(
			'FileSaver: could not attach poster to disk file ' . $diskFile->getId() . ': ' . $reason,
			'stafftrack',
		);
	}

	/**
	 * @param string[] $attachmentTokens
	 */
	private function makePersistent(PendingFileCollection $pendingFiles, array $attachmentTokens): void
	{
		foreach ($attachmentTokens as $token)
		{
			$pendingFiles->get($token)?->makePersistent();
		}
	}

	private function resolveFolder(int $userId): Result
	{
		$result = new Result();

		$storage = Driver::getInstance()->getStorageByUserId($userId);
		if (!$storage)
		{
			return $result->addError(new Error('Could not obtain user storage'));
		}

		$folder = $storage->getFolderForUploadedFiles();
		if (!$folder)
		{
			return $result->addError(new Error('Could not obtain upload folder'));
		}

		if (!$folder->canAdd($storage->getSecurityContext($userId)))
		{
			return $result->addError(new Error('Access denied'));
		}

		return $result->setData(['folder' => $folder]);
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, File>
	 */
	private function addFilesToFolder(Folder $folder, array $fileIds, int $userId): array
	{
		$diskFiles = [];
		foreach ($fileIds as $position => $fileId)
		{
			$fileArray = CFile::getFileArray($fileId);
			if (!$fileArray)
			{
				continue;
			}

			$diskFile = $folder->addFile(
				[
					'NAME' => Text::correctFilename($fileArray['ORIGINAL_NAME']),
					'FILE_ID' => $fileId,
					'CONTENT_PROVIDER' => null,
					'SIZE' => $fileArray['FILE_SIZE'],
					'CREATED_BY' => $userId,
					'UPDATE_TIME' => null,
				],
				[],
				true,
			);

			if ($diskFile instanceof File)
			{
				$diskFiles[$position] = $diskFile;
			}
		}

		return $diskFiles;
	}
}
