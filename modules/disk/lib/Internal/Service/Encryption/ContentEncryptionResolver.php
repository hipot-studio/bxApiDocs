<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

use Bitrix\Disk\File;
use Bitrix\Disk\FileLink;
use Bitrix\Disk\Public\Enum\ContentEncryptionState;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\UI\Viewer\PreviewManager;
use Throwable;

/**
 * Decides whether the content of a write is an Office document encrypted with a password, reading as little
 * as the content allows. Content that is not an OOXML candidate gets no state; content that could not be read
 * gets none either, and is checked later. A failure here never fails the write.
 */
class ContentEncryptionResolver
{
	/** @var array<int, true> Ids of b_file whose cloud head is a compound file the check could not finish. */
	private array $uncheckedCloudCompounds = [];

	public function __construct(
		private readonly StoredContent $storedContent = new BFileStoredContent(),
		private readonly EncryptedOfficeDetector $detector = new EncryptedOfficeDetector(),
	)
	{
	}

	/**
	 * Judges an upload while its bytes are still at hand: the temporary file or the given content.
	 *
	 * @param string $name Name the file is written under.
	 * @param array $fileArray Structure like $_FILES.
	 */
	public function detectForUpload(string $name, array $fileArray): ?ContentEncryptionState
	{
		if (!EncryptedOfficeDetector::isCandidateName($name))
		{
			return null;
		}

		try
		{
			if (isset($fileArray['content']) && is_string($fileArray['content']))
			{
				return $this->detector->detect(new StringByteSource($fileArray['content']));
			}

			$path = $fileArray['tmp_name'] ?? null;
			if (!is_string($path) || $path === '' || !is_file($path))
			{
				return null;
			}

			return $this->detector->detect(new LocalPathByteSource($path));
		}
		catch (Throwable $exception)
		{
			$this->logFailure($exception);

			return null;
		}
	}

	/**
	 * Judges content already stored in b_file during a write. Content in a cloud is judged by its head only:
	 * a compound file there is left unchecked rather than downloaded inside the write.
	 *
	 * @param string $name Name the file is written under.
	 * @param int $fileId Id of the row of b_file.
	 */
	public function detectForWrite(string $name, int $fileId): ?ContentEncryptionState
	{
		if ($fileId <= 0 || !EncryptedOfficeDetector::isCandidateName($name))
		{
			return null;
		}

		try
		{
			if ($this->storedContent->isInCloud($fileId) === false)
			{
				$path = $this->storedContent->getLocalPath($fileId);

				return $path === null ? null : $this->detector->detect(new LocalPathByteSource($path));
			}

			$head = $this->storedContent->readHead($fileId);
			if ($head === null || EncryptedOfficeDetector::isCfbHead($head))
			{
				return null;
			}

			return $this->detector->detect(new StringByteSource($head), $head);
		}
		catch (Throwable $exception)
		{
			$this->logFailure($exception);

			return null;
		}
	}

	/**
	 * The state of the current content of a file, checked and written once when unknown. Called where
	 * the content or a preview of it is needed anyway; a link is answered by its original.
	 *
	 * @param File $file File or link.
	 * @param string|null $localPath Local path of the same content the caller already holds.
	 * @return ContentEncryptionState|null Null when the content could not be read.
	 */
	public function resolve(File $file, ?string $localPath = null): ?ContentEncryptionState
	{
		$realFile = $file instanceof FileLink ? $file->getRealObject() : $file;
		if (!$realFile instanceof File)
		{
			return null;
		}

		$state = $realFile->getContentEncryptionState();
		if ($state !== null)
		{
			return $state;
		}

		if (!EncryptedOfficeDetector::isCandidateName((string)$realFile->getName()))
		{
			return ContentEncryptionState::Plain;
		}

		$fileId = (int)$realFile->getFileId();
		$state = $this->detectStored($fileId, $localPath);
		if ($state === null)
		{
			return null;
		}

		$this->writeObjectState((int)$realFile->getId(), $fileId, $state);
		$realFile->rememberContentEncryptionState($state);

		return $state;
	}

	/**
	 * Whether a conversion of the current content is not to be ordered: the content is encrypted, or it is
	 * a compound file in a cloud left unchecked, which under an OOXML name is what an encrypted document is.
	 * Nothing is written for the latter: it is a guess, not a check. A ready view outweighs the guess:
	 * the transformer opened that content once (a renamed .doc). The view is VIEW_ID of the object or version,
	 * or the preview PreviewManager keeps in b_file_preview by FILE_ID.
	 */
	public function refusesConversion(File $file): bool
	{
		$state = $this->resolve($file);
		$realFile = $file instanceof FileLink ? $file->getRealObject() : $file;

		return $state === ContentEncryptionState::Encrypted
			|| (
				$state === null
				&& $realFile instanceof File
				&& $this->isUncheckedCloudCompound((int)$realFile->getFileId())
				&& !$this->hasReadyView((int)$realFile->getFileId(), $realFile->getViewId())
			)
		;
	}

	/**
	 * The same as refusesConversion() for the content of a version.
	 */
	public function refusesConversionOfVersion(Version $version): bool
	{
		$state = $this->resolveVersion($version);

		return $state === ContentEncryptionState::Encrypted
			|| (
				$state === null
				&& $this->isUncheckedCloudCompound((int)$version->getFileId())
				&& !$this->hasReadyView((int)$version->getFileId(), $version->getViewId())
			)
		;
	}

	/**
	 * The state of the content of a version, checked and written once when unknown.
	 *
	 * @param Version $version Version.
	 * @param string|null $localPath Local path of the same content the caller already holds.
	 * @return ContentEncryptionState|null Null when the content could not be read.
	 */
	public function resolveVersion(Version $version, ?string $localPath = null): ?ContentEncryptionState
	{
		$state = $version->getContentEncryptionState();
		if ($state !== null)
		{
			return $state;
		}

		if (!EncryptedOfficeDetector::isCandidateName((string)$version->getName()))
		{
			return ContentEncryptionState::Plain;
		}

		$fileId = (int)$version->getFileId();
		$state = $this->detectStored($fileId, $localPath);
		if ($state === null)
		{
			return null;
		}

		// The bytes of the version may be the current content of the file as well.
		$this->writeObjectState((int)$version->getObjectId(), $fileId, $state);
		$version->rememberContentEncryptionState($state);

		return $state;
	}

	/**
	 * Reads a stored content to the least it takes: a local file by seeking, a cloud one by its head.
	 * A compound file in a cloud is not fetched whole: it stays unchecked until a caller holding its bytes
	 * locally (the search indexer) passes their path.
	 */
	private function hasReadyView(int $fileId, mixed $viewId): bool
	{
		if ((int)$viewId > 0)
		{
			return true;
		}

		$preview = (new PreviewManager())->getFilePreviewEntryByFileId($fileId);

		return !empty($preview['PREVIEW_ID']);
	}

	private function isUncheckedCloudCompound(int $fileId): bool
	{
		return isset($this->uncheckedCloudCompounds[$fileId]);
	}

	private function detectStored(int $fileId, ?string $localPath): ?ContentEncryptionState
	{
		if ($fileId <= 0)
		{
			return null;
		}

		try
		{
			if ($localPath !== null && is_file($localPath))
			{
				return $this->detector->detect(new LocalPathByteSource($localPath));
			}

			if ($this->storedContent->isInCloud($fileId) === false)
			{
				$path = $this->storedContent->getLocalPath($fileId);

				return $path === null ? null : $this->detector->detect(new LocalPathByteSource($path));
			}

			$head = $this->storedContent->readHead($fileId);
			if ($head === null)
			{
				return null;
			}
			if (!EncryptedOfficeDetector::isCfbHead($head))
			{
				return $this->detector->detect(new StringByteSource($head), $head);
			}

			$this->uncheckedCloudCompounds[$fileId] = true;

			return null;
		}
		catch (Throwable $exception)
		{
			$this->logFailure($exception);

			return null;
		}
	}

	/**
	 * Writes the state of the content $fileId to the file and its versions holding that content, over
	 * "not checked" only: a file that has got other content since keeps it unchecked.
	 */
	private function writeObjectState(int $objectId, int $fileId, ContentEncryptionState $state): void
	{
		if ($objectId <= 0 || $fileId <= 0)
		{
			return;
		}

		$connection = Application::getConnection();
		$value = $state->value;
		$connection->queryExecute(
			"UPDATE b_disk_object SET ENCRYPTION_STATE = {$value}"
			. " WHERE ID = {$objectId} AND FILE_ID = {$fileId} AND ENCRYPTION_STATE IS NULL"
		);
		$connection->queryExecute(
			"UPDATE b_disk_version SET ENCRYPTION_STATE = {$value}"
			. " WHERE OBJECT_ID = {$objectId} AND FILE_ID = {$fileId} AND ENCRYPTION_STATE IS NULL"
		);
	}

	protected function getStoredContent(): StoredContent
	{
		return $this->storedContent;
	}

	protected function getDetector(): EncryptedOfficeDetector
	{
		return $this->detector;
	}

	protected function logFailure(Throwable $exception): void
	{
		Application::getInstance()->getExceptionHandler()->writeToLog($exception);
	}
}
