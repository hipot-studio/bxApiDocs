<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Item;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Util\Filename;
use Bitrix\Sign\Util\Request\File as FileUtil;

/**
 * Snapshots of the copies handed out to the recipients. The snapshot is what the recipient was given,
 * so it is written once and never rebuilt: the data of the employee may change later, the file may not.
 *
 * Only the write of the file into the link of the member is taken from the signing path. The date of
 * the signing, the legal log, the receipt of the company and the grid of personal documents belong to
 * a document that is being signed, and a hand-out document is never signed.
 */
class IssuedFileService
{
	public const ERROR_CODE_CONTENT_INVALID = 'SIGN_HAND_OUT_CONTENT_INVALID';
	public const ERROR_CODE_ARCHIVE_UNAVAILABLE = 'SIGN_HAND_OUT_ARCHIVE_UNAVAILABLE';
	public const ERROR_CODE_ORIGINAL_SNAPSHOT_INVALID = 'SIGN_HAND_OUT_ORIGINAL_SNAPSHOT_INVALID';
	public const ERROR_CODE_ORIGINAL_SNAPSHOT_IO = 'SIGN_HAND_OUT_ORIGINAL_SNAPSHOT_IO';

	private const FILE_NAME_PREFIX = 'hand_out_';
	private const FILE_EXTENSION = 'pdf';
	private const FILE_TYPE = 'application/pdf';
	private const ARCHIVE_EXTENSION = 'zip';
	private const ARCHIVE_TYPE = 'application/zip';
	private const MAX_SOURCE_FILES = 100;
	private const MAX_SNAPSHOT_BYTES = 128000000;
	private readonly \Closure $archiveFactory;
	private readonly \Closure $archiveReader;
	private readonly int $maxSnapshotBytes;

	public function __construct(
		private readonly FileRepository $fileRepository,
		private readonly EntityFileRepository $entityFileRepository,
		?\Closure $archiveFactory = null,
		?\Closure $archiveReader = null,
		?int $maxSnapshotBytes = null,
	)
	{
		$this->archiveFactory = $archiveFactory ?? static fn(): \ZipArchive => new \ZipArchive();
		$this->archiveReader = $archiveReader ?? static fn(string $path): string|false => Main\IO\File::getFileContents($path);
		$this->maxSnapshotBytes = $maxSnapshotBytes ?? self::MAX_SNAPSHOT_BYTES;
	}

	/**
	 * Whether this recipient already holds the copy of this document. Asked before the build: rebuilding
	 * a snapshot is both the expensive half of the step and the one thing the snapshot must not do.
	 */
	public function hasSnapshot(Item\Member $member): bool
	{
		if ($member->id === null)
		{
			return false;
		}

		return $this->entityFileRepository->getOne(
			EntityType::MEMBER,
			$member->id,
			EntityFileCode::ISSUED,
		) !== null;
	}

	/**
	 * Which of these members already hold their copy, in one query. A step walks the whole kit of its
	 * recipient on every pass, and asking pair by pair is a query per template of the operation.
	 *
	 * @param list<int> $memberIds
	 *
	 * @return array<int, true> by member identifier
	 */
	public function listMembersWithSnapshot(array $memberIds): array
	{
		$holders = [];
		$links = $this->entityFileRepository->listByEntityIdsAndCode(
			EntityType::MEMBER,
			$memberIds,
			EntityFileCode::ISSUED,
		);
		foreach ($links as $link)
		{
			$holders[$link->entityId] = true;
		}

		return $holders;
	}

	/**
	 * The name a snapshot is served under - to the browser as a single file and to an archive as one of
	 * its entries, so that a document is called the same wherever the employee meets it. The stored name
	 * of the snapshot is a technical one and never reaches them: the document is known by its title.
	 *
	 * The title is sanitized before it is fitted to the file system, because a title like `CON:` becomes
	 * a device name only once the colon is gone.
	 */
	public function makeDownloadName(?string $documentTitle, ?string $storedName): string
	{
		$title = FileUtil::sanitizeFilename((string)$documentTitle) ?? FileUtil::getRandomName();
		$extension = Main\IO\Path::getExtension((string)$storedName);
		if ($extension === '')
		{
			$extension = self::FILE_EXTENSION;
		}

		$name = strcasecmp(Main\IO\Path::getExtension($title), $extension) === 0
			? $title
			: $title . '.' . $extension;

		return Filename::forFileSystem($name);
	}

	public function saveSnapshot(
		Item\Document $document,
		Item\Member $member,
		Item\Fs\FileContent $content,
		?array $metadata = null,
	): Main\Result
	{
		$result = $this->validatePair($document, $member);
		if (!$result->isSuccess())
		{
			return $result;
		}

		if ((string)$content->data === '')
		{
			return $this->contentInvalidError('Content of the issued file is empty');
		}

		if (strlen((string)$content->data) > $this->maxSnapshotBytes)
		{
			return $this->contentInvalidError('Content of the issued file is too large');
		}

		$extension = $this->resolveExtension($metadata['name'] ?? null);
		$file = new Item\Fs\File(
			name: self::FILE_NAME_PREFIX . FileUtil::getRandomName() . '.' . $extension,
			type: is_string($metadata['type'] ?? null) && $metadata['type'] !== ''
				? $metadata['type']
				: self::FILE_TYPE,
			content: $content,
		);

		$putResult = $this->fileRepository->put($file);
		if (!$putResult->isSuccess())
		{
			return $putResult;
		}

		if ($file->id === null)
		{
			return $result->addError(new Main\Error('Issued file is saved without an identifier'));
		}

		$addResult = $this->entityFileRepository->add(new Item\EntityFile(
			id: null,
			entityTypeId: EntityType::MEMBER,
			entityId: $member->id,
			code: EntityFileCode::ISSUED,
			fileId: $file->id,
		));

		if (!$addResult->isSuccess())
		{
			// the file nobody points at is deleted here and not left for a cleaner: the cleaner follows
			// the very row that failed to appear
			$this->fileRepository->deleteById($file->id);
		}

		return $addResult;
	}

	/**
	 * @param list<array{fileId: int, name?: ?string, type?: ?string}> $sourceFiles
	 */
	public function saveOriginalSnapshot(
		Item\Document $document,
		Item\Member $member,
		array $sourceFiles,
	): Main\Result
	{
		$result = $this->validatePair($document, $member);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if ($sourceFiles === [] || count($sourceFiles) > self::MAX_SOURCE_FILES)
		{
			return $result->addError(new Main\Error(
				'Original source files are invalid',
				self::ERROR_CODE_ORIGINAL_SNAPSHOT_INVALID,
			));
		}

		$files = [];
		$totalBytes = 0;
		foreach ($sourceFiles as $sourceFile)
		{
			$fileId = (int)($sourceFile['fileId'] ?? 0);
			$file = $fileId > 0 ? $this->fileRepository->getById($fileId, true) : null;
			if ($file === null || $file->content->data === null || $file->content->data === '')
			{
				return $result->addError(new Main\Error(
					'Original source file is unavailable',
					self::ERROR_CODE_ORIGINAL_SNAPSHOT_INVALID,
				));
			}

			$totalBytes += strlen($file->content->data);
			if ($totalBytes > $this->maxSnapshotBytes)
			{
				return $result->addError(new Main\Error(
					'Original source files are too large',
					self::ERROR_CODE_ORIGINAL_SNAPSHOT_INVALID,
				));
			}
			$files[] = [
				'name' => $this->makeSafeOriginalName((string)($sourceFile['name'] ?? $file->name)),
				'type' => (string)($sourceFile['type'] ?? $file->type),
				'content' => $file->content,
			];
		}

		if (count($files) === 1)
		{
			return $this->saveSnapshot($document, $member, $files[0]['content'], [
				'name' => $files[0]['name'],
				'type' => $files[0]['type'],
			]);
		}

		$archiveContent = $this->makeOriginalsArchive($files);
		if (!$archiveContent instanceof Item\Fs\FileContent)
		{
			return $result->addErrors($archiveContent->getErrors());
		}

		return $this->saveSnapshot($document, $member, $archiveContent, [
			'name' => 'documents.' . self::ARCHIVE_EXTENSION,
			'type' => self::ARCHIVE_TYPE,
		]);
	}

	/**
	 * @param list<array{name: string, type: string, content: Item\Fs\FileContent}> $files
	 */
	private function makeOriginalsArchive(array $files): Main\Result|Item\Fs\FileContent
	{
		if (!class_exists(\ZipArchive::class))
		{
			return $this->archiveUnavailableError('ZipArchive is not available');
		}

		$path = \CTempFile::GetFileName('hand_out_originals.zip');
		(new Main\IO\Directory(Main\IO\Path::getDirectory($path)))->create();
		$zip = ($this->archiveFactory)();
		if (!$zip instanceof \ZipArchive)
		{
			return $this->archiveUnavailableError('ZipArchive factory returned an invalid object');
		}
		if ($zip->open($path, \ZipArchive::CREATE) !== true)
		{
			$this->deleteArchiveFile($path);

			return $this->archiveIoError('Unable to create original files archive');
		}

		$usedNames = [];
		foreach ($files as $file)
		{
			$name = Filename::resolveUnique($file['name'], $usedNames);
			$usedNames[Filename::entryKey($name)] = true;
			if (!$zip->addFromString($name, (string)$file['content']->data))
			{
				$zip->close();
				$this->deleteArchiveFile($path);

				return $this->archiveIoError('Unable to add an original file to archive');
			}
			if (!$zip->setCompressionName($name, \ZipArchive::CM_STORE))
			{
				$zip->close();
				$this->deleteArchiveFile($path);

				return $this->archiveIoError('Unable to configure an original file in archive');
			}
		}
		if (!$zip->close())
		{
			$this->deleteArchiveFile($path);

			return $this->archiveIoError('Unable to close original files archive');
		}
		$data = ($this->archiveReader)($path);
		$this->deleteArchiveFile($path);

		return is_string($data) && $data !== ''
			? new Item\Fs\FileContent($data)
			: $this->archiveIoError('Unable to read original files archive');
	}

	private function archiveIoError(string $message): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			$message,
			self::ERROR_CODE_ORIGINAL_SNAPSHOT_IO,
		));
	}

	private function archiveUnavailableError(string $message): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			$message,
			self::ERROR_CODE_ARCHIVE_UNAVAILABLE,
		));
	}

	private function deleteArchiveFile(string $path): void
	{
		if (Main\IO\File::isFileExists($path))
		{
			Main\IO\File::deleteFile($path);
		}
	}

	private function contentInvalidError(string $message): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error(
			$message,
			self::ERROR_CODE_CONTENT_INVALID,
		));
	}

	private function makeSafeOriginalName(string $name): string
	{
		$name = Main\IO\Path::getName($name);
		$name = FileUtil::sanitizeFilename($name) ?? FileUtil::getRandomName();

		return Filename::forFileSystem($name);
	}

	private function resolveExtension(mixed $name): string
	{
		$extension = mb_strtolower(Main\IO\Path::getExtension(is_string($name) ? $name : ''));

		return preg_match('/^[a-z0-9]{1,10}$/D', $extension) === 1 ? $extension : self::FILE_EXTENSION;
	}

	private function validatePair(Item\Document $document, Item\Member $member): Main\Result
	{
		$result = new Main\Result();
		if ($member->id === null)
		{
			$result->addError(new Main\Error('Member id is required'));
		}

		if ($document->id === null)
		{
			$result->addError(new Main\Error('Document id is required'));
		}

		if ($member->id !== null && $document->id !== null && $member->documentId !== $document->id)
		{
			$result->addError(new Main\Error('Document id mismatch'));
		}

		return $result;
	}
}
