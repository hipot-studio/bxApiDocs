<?php

namespace Bitrix\Sign\Service\Sign;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Item\Sign\ArchiveEntry;
use Bitrix\Sign\Result\Service\Sign\CreateFileArchiveResult;
use Bitrix\Sign\Util\Filename;
use Bitrix\Sign\Util\Request;

/**
 * Builds a temporary zip from arbitrary storage files. Callers supply entry names; this service
 * only sanitizes them, resolves collisions, and packs bytes from disk.
 */
class FileArchiveService
{
	public const ERROR_CODE_FILE_NOT_FOUND = 'ARCHIVE_FILE_NOT_FOUND';
	public const ERROR_CODE_NO_FILES = 'ARCHIVE_NO_FILES';

	private const FALLBACK_DOWNLOAD_FILENAME = 'archive';

	/**
	 * @param list<ArchiveEntry> $entries
	 */
	public function createFromEntries(
		array $entries,
		?string $archiveTitle = null,
		string $tempNamePrefix = 'file_archive',
		string $fallbackDownloadFilename = self::FALLBACK_DOWNLOAD_FILENAME,
	): Main\Result|CreateFileArchiveResult
	{
		if (!class_exists(\ZipArchive::class))
		{
			return (new Main\Result())->addError(new Error('ZipArchive is not available', 'ZIP_NOT_AVAILABLE'));
		}

		$entries = array_values($entries);
		if ($entries === [])
		{
			return (new Main\Result())->addError(new Error('Archive has no files', self::ERROR_CODE_NO_FILES));
		}

		$zipPath = \CTempFile::GetFileName($tempNamePrefix . '.zip');
		$dir = Main\IO\Path::getDirectory($zipPath);
		(new Main\IO\Directory($dir))->create();
		// ZipArchive::open(CREATE) can return true even when $dir is missing; close() then
		// fails with "Failure to create temporary file". Catch the real cause early.
		if (!is_dir($dir) || !is_writable($dir))
		{
			return (new Main\Result())->addError(new Error(
				'Temporary directory for archive is not writable',
				'ZIP_TEMP_DIR_NOT_WRITABLE',
			));
		}

		$zip = new \ZipArchive();
		if ($zip->open($zipPath, \ZipArchive::CREATE) !== true)
		{
			return (new Main\Result())->addError(new Error('Failed to create archive', 'ZIP_CREATE_ERROR'));
		}

		$usedNames = [];
		foreach ($entries as $entry)
		{
			$fileArray = \CFile::MakeFileArray($entry->fileId);
			$absPath = $fileArray['tmp_name'] ?? null;
			if (!$absPath || !Main\IO\File::isFileExists($absPath))
			{
				return $this->abortZip($zip, $zipPath, 'Archive file not found', self::ERROR_CODE_FILE_NOT_FOUND);
			}

			$entryName = $this->resolveUniqueEntryName($entry->desiredName, $usedNames);
			$usedNames[self::entryNameKey($entryName)] = true;
			if (!$zip->addFile($absPath, $entryName))
			{
				return $this->abortZip($zip, $zipPath, 'Failed to add file to archive', 'ZIP_ADD_FILE_ERROR');
			}
		}

		if (!$zip->close())
		{
			if (Main\IO\File::isFileExists($zipPath))
			{
				Main\IO\File::deleteFile($zipPath);
			}

			return (new Main\Result())->addError(new Error('Failed to close archive', 'ZIP_CLOSE_ERROR'));
		}

		$sanitizedTitle = Request\File::sanitizeFilename($archiveTitle ?? '');
		$fallback = $fallbackDownloadFilename !== '' ? $fallbackDownloadFilename : self::FALLBACK_DOWNLOAD_FILENAME;
		$fileName = Filename::forFileSystem(($sanitizedTitle ?: $fallback) . '.zip');

		return new CreateFileArchiveResult($zipPath, $fileName);
	}

	/**
	 * The name is sanitized first and only then fitted to the file system: a title like `CON:` is a
	 * device name only after the colon is gone, and the check has to see the name the user will
	 * actually get.
	 *
	 * @param array<string, true> $usedNames keys of the names already taken by the archive
	 */
	private function resolveUniqueEntryName(string $rawName, array $usedNames): string
	{
		$sanitized = Request\File::sanitizeFilename($rawName) ?? Request\File::getRandomName();
		$name = Filename::forFileSystem($sanitized);

		if (!isset($usedNames[self::entryNameKey($name)]))
		{
			return $name;
		}

		$dotPosition = Main\Text\UtfSafeString::getLastPosition($name, '.');
		$nameWithoutExt = $dotPosition === false ? $name : mb_substr($name, 0, $dotPosition);
		$extension = $dotPosition === false ? '' : mb_substr($name, $dotPosition + 1);

		$counter = 1;
		do
		{
			$candidate = $extension === ''
				? "$nameWithoutExt ($counter)"
				: "$nameWithoutExt ($counter).$extension"
			;
			$counter++;
		}
		while (isset($usedNames[self::entryNameKey($candidate)]));

		return $candidate;
	}

	/**
	 * Names are told apart the way a file system tells them apart: `Report.pdf` and `report.pdf` are
	 * one and the same path on Windows and macOS, so the second one has to get a suffix. The entry
	 * itself keeps the case of the title.
	 */
	private static function entryNameKey(string $entryName): string
	{
		return mb_strtolower($entryName);
	}

	private function abortZip(\ZipArchive $zip, string $zipPath, string $message, string $code): Main\Result
	{
		$zip->close();
		if (Main\IO\File::isFileExists($zipPath))
		{
			Main\IO\File::deleteFile($zipPath);
		}

		return (new Main\Result())->addError(new Error($message, $code));
	}
}
