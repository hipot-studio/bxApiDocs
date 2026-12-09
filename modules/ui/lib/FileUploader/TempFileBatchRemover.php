<?php

namespace Bitrix\UI\FileUploader;

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\SystemException;

/**
 * Removes temp file rows in batches: content first, then rows, then b_files and parts.
 * Bypasses TempFileTable::onDelete() and repeats its effects for a whole batch.
 *
 * @internal
 */
final class TempFileBatchRemover
{
	private const CHUNK_SIZE = 500;

	/** @var \Closure(int): ?\CCloudStorageBucket */
	private \Closure $bucketFactory;

	/**
	 * @param callable(int): ?\CCloudStorageBucket|null $bucketFactory Resolves a bucket by BUCKET_ID.
	 */
	public function __construct(?callable $bucketFactory = null)
	{
		$this->bucketFactory =
			$bucketFactory === null
				? self::createBucket(...)
				: \Closure::fromCallable($bucketFactory)
		;
	}

	/**
	 * @param string[] $guids
	 * @return array<int, string> Rows kept because their content removal failed: ID => GUID.
	 */
	public function removeByGuids(array $guids): array
	{
		$guids = array_values(array_unique($guids));
		$buckets = [];
		$failed = [];
		foreach (array_chunk($guids, self::CHUNK_SIZE) as $chunk)
		{
			$tempFiles = TempFileTable::getList(['filter' => ['@GUID' => $chunk]])->fetchCollection();
			$failed += $this->removeRows($tempFiles, $buckets);
		}

		return $failed;
	}

	/**
	 * @param iterable<TempFile> $tempFiles Rows with all fields selected.
	 * @return array<int, string> Rows kept because their content removal failed: ID => GUID.
	 */
	public function removeCollection(iterable $tempFiles): array
	{
		$buckets = [];

		return $this->removeRows($tempFiles, $buckets);
	}

	/**
	 * @param iterable<TempFile> $tempFiles
	 * @param array<int, ?\CCloudStorageBucket> $buckets Buckets resolved within the current call.
	 * @return array<int, string>
	 */
	private function removeRows(iterable $tempFiles, array &$buckets): array
	{
		$failed = [];
		$withFile = [];
		$noFile = [];
		foreach ($tempFiles as $tempFile)
		{
			try
			{
				if ($tempFile->isCloud())
				{
					$bucket = $this->resolveBucket($tempFile->getBucketId(), $buckets);
					if ($bucket)
					{
						$tempFile->useBucket($bucket);
					}
				}

				$tempFile->purgeContent(false);
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				$failed[$tempFile->getId()] = $tempFile->getGuid();

				continue;
			}

			if ($tempFile->getFileId() > 0)
			{
				$withFile[$tempFile->getId()] = $tempFile->getFileId();
			}
			else
			{
				$noFile[] = $tempFile->getId();
			}
		}

		if (empty($withFile) && empty($noFile))
		{
			return $failed;
		}

		if ($noFile)
		{
			// A concurrent commit() may have linked a b_file to the row after it was read.
			TempFileTable::deleteByFilter(['@ID' => $noFile, '=FILE_ID' => null]);
		}

		if ($withFile)
		{
			$this->removeRowsWithBFiles($withFile);
		}

		TempFilePartTable::deleteByFilter(['@TEMP_FILE_ID' => array_merge(array_keys($withFile), $noFile)]);

		return $failed;
	}

	/**
	 * b_files are deleted only if this call has deleted all their rows: a missing row may have been
	 * taken by a concurrent makePersistent(), and its b_file now belongs to the consumer.
	 *
	 * @param array<int, int> $withFile ID => FILE_ID.
	 */
	private function removeRowsWithBFiles(array $withFile): void
	{
		TempFileTable::deleteByFilter(['@ID' => array_keys($withFile)]);
		$deletedCount = (int)TempFileTable::getEntity()->getConnection()->getAffectedRowsCount();

		$exceptionHandler = Application::getInstance()->getExceptionHandler();
		if ($deletedCount !== count($withFile))
		{
			$exceptionHandler->writeToLog(new SystemException(
				sprintf(
					'Temp file rows were removed concurrently (%d of %d deleted), b_files kept: %s',
					$deletedCount,
					count($withFile),
					implode(',', $withFile)
				)
			));

			return;
		}

		foreach ($withFile as $fileId)
		{
			try
			{
				\CFile::delete($fileId);
			}
			catch (\Throwable $exception)
			{
				$exceptionHandler->writeToLog($exception);
			}
		}
	}

	/**
	 * @param array<int, ?\CCloudStorageBucket> $buckets
	 */
	private function resolveBucket(int $bucketId, array &$buckets): ?\CCloudStorageBucket
	{
		if (!array_key_exists($bucketId, $buckets))
		{
			$buckets[$bucketId] = ($this->bucketFactory)($bucketId);
		}

		return $buckets[$bucketId];
	}

	private static function createBucket(int $bucketId): ?\CCloudStorageBucket
	{
		if (!Loader::includeModule('clouds'))
		{
			return null;
		}

		$bucket = new \CCloudStorageBucket($bucketId);

		return $bucket->init() ? $bucket : null;
	}
}
