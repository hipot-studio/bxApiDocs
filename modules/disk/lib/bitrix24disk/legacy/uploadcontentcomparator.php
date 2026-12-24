<?php

namespace Bitrix\Disk\Bitrix24Disk\Legacy;

use Bitrix\Disk\Bitrix24Disk\TmpFile;
use Bitrix\Disk\File;
use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\File\Internal\FileDuplicateTable;
use Bitrix\Main\File\Internal\FileHashTable;
use Bitrix\Main\IO\Path;
use Bitrix\Main\Loader;

/**
 * Tells whether an upload of the desktop client carries the very content the file already holds.
 *
 * The sizes are compared first. When both sides are local files the bytes are compared; when a side lies
 * in a cloud bucket, the hashes are, as the storage keeps them: the hash of the stored content and the
 * hash (ETag) the bucket reports for its object. Nothing is downloaded from a bucket: an unknown hash means
 * the contents are not known to be the same.
 */
class UploadContentComparator
{
	private const READ_CHUNK_SIZE = 1048576;

	public function isSame(File $file, TmpFile $tmpFile): bool
	{
		$head = $this->getFileArray((int)$file->getFileId());
		if (!$head)
		{
			return false;
		}

		$isUploadInCloud = (bool)$tmpFile->isCloud();
		$size = $isUploadInCloud ? $tmpFile->getSize() : $this->measureLocalFile((string)$tmpFile->getAbsolutePath());
		if ($size === null || $size === '' || (int)$head['FILE_SIZE'] !== (int)$size)
		{
			return false;
		}
		$size = (int)$size;

		if ($isUploadInCloud && (int)$tmpFile->getReceivedSize() < $size)
		{
			return false;
		}

		if ($size === 0)
		{
			return true;
		}

		$isHeadLocal = empty($head['HANDLER_ID']);
		$headPath = $isHeadLocal ? $this->getLocalPath($head) : null;
		if ($isHeadLocal && !$isUploadInCloud)
		{
			return $this->haveSameBytes($headPath, (string)$tmpFile->getAbsolutePath());
		}

		$uploadHash = $isUploadInCloud
			? $this->findCloudObjectHash((int)$tmpFile->getBucketId(), '/' . ltrim((string)$tmpFile->getPath(), '/'))
			: $this->hashLocalFile((string)$tmpFile->getAbsolutePath())
		;
		if (!$uploadHash)
		{
			return false;
		}

		$headHash = $this->findStoredHash((int)$head['ID']);
		if (!$headHash)
		{
			$headHash = $isHeadLocal
				? $this->hashLocalFile($headPath)
				: $this->findCloudObjectHash(
					(int)$head['HANDLER_ID'],
					preg_replace('#[\\\\/]+#', '/', '/' . $head['SUBDIR'] . '/' . $head['FILE_NAME']),
				)
			;
		}

		return $headHash && $this->normalizeHash($headHash) === $this->normalizeHash($uploadHash);
	}

	protected function getFileArray(int $fileId): ?array
	{
		if ($fileId <= 0)
		{
			return null;
		}

		$fileArray = \CFile::getFileArray($fileId);

		return is_array($fileArray) ? $fileArray : null;
	}

	/**
	 * Returns the hash main keeps for the stored content (only with the control of duplicates), also when
	 * the content is a duplicate that points to an original.
	 */
	protected function findStoredHash(int $fileId): ?string
	{
		$row = FileHashTable::getRow(['select' => ['FILE_HASH'], 'filter' => ['=FILE_ID' => $fileId]]);
		if (empty($row['FILE_HASH']))
		{
			$duplicate = FileDuplicateTable::getRow([
				'select' => ['ORIGINAL_ID'],
				'filter' => ['=DUPLICATE_ID' => $fileId],
			]);
			if (empty($duplicate['ORIGINAL_ID']))
			{
				return null;
			}
			$row = FileHashTable::getRow([
				'select' => ['FILE_HASH'],
				'filter' => ['=FILE_ID' => (int)$duplicate['ORIGINAL_ID']],
			]);
		}

		return empty($row['FILE_HASH']) ? null : (string)$row['FILE_HASH'];
	}

	/**
	 * Returns the hash the bucket reports for its object (ETag), asked for by the metadata of the object.
	 */
	protected function findCloudObjectHash(int $bucketId, string $path): ?string
	{
		if ($bucketId <= 0 || !Loader::includeModule('clouds'))
		{
			return null;
		}

		try
		{
			$bucket = new \CCloudStorageBucket($bucketId);
			if (!$bucket->init())
			{
				return null;
			}
			// The service is asked directly: the bucket falls back to listing the whole directory when
			// the service cannot tell the metadata of one object, and then the hash is just unknown.
			$fileInfo = $bucket->getService()->GetFileInfo($bucket->getBucketArray(), $path);
			if ($fileInfo === false && $bucket->RenewToken())
			{
				$fileInfo = $bucket->getService()->GetFileInfo($bucket->getBucketArray(), $path);
			}
		}
		catch (\Throwable)
		{
			return null;
		}

		return is_array($fileInfo) && !empty($fileInfo['hash']) ? (string)$fileInfo['hash'] : null;
	}

	protected function measureLocalFile(string $path): ?int
	{
		if ($path === '' || !is_file($path))
		{
			return null;
		}
		clearstatcache(true, $path);
		$size = filesize($path);

		return $size === false ? null : $size;
	}

	protected function hashLocalFile(string $path): ?string
	{
		if ($path === '' || !is_file($path))
		{
			return null;
		}

		$hash = hash_file('md5', $path);

		return $hash === false ? null : $hash;
	}

	private function getLocalPath(array $fileArray): string
	{
		return Path::convertLogicalToPhysical(
			Application::getDocumentRoot()
			. '/' . Option::get('main', 'upload_dir', 'upload')
			. '/' . $fileArray['SUBDIR'] . '/' . $fileArray['FILE_NAME']
		);
	}

	private function haveSameBytes(string $firstPath, string $secondPath): bool
	{
		$first = @fopen($firstPath, 'rb');
		if ($first === false)
		{
			return false;
		}
		$second = @fopen($secondPath, 'rb');
		if ($second === false)
		{
			fclose($first);

			return false;
		}

		try
		{
			while (true)
			{
				$firstChunk = fread($first, self::READ_CHUNK_SIZE);
				$secondChunk = fread($second, self::READ_CHUNK_SIZE);
				if ($firstChunk === false || $secondChunk === false || $firstChunk !== $secondChunk)
				{
					return false;
				}
				if ($firstChunk === '')
				{
					return feof($first) && feof($second);
				}
			}
		}
		finally
		{
			fclose($first);
			fclose($second);
		}
	}

	private function normalizeHash(string $hash): string
	{
		return mb_strtolower(trim($hash, " \"'"));
	}
}
