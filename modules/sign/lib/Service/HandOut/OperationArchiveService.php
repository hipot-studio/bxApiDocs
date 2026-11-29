<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItemCollection;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Util\Filename;
use Bitrix\Sign\Util\Request;
use Throwable;

class OperationArchiveService
{
	public const ERROR_CODE_NO_SNAPSHOTS = 'SIGN_HAND_OUT_ARCHIVE_NO_SNAPSHOTS';
	public const ERROR_CODE_FILE_NOT_FOUND = 'SIGN_HAND_OUT_ARCHIVE_FILE_NOT_FOUND';
	public const ERROR_CODE_FILE_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_ARCHIVE_FILE_LIMIT_EXCEEDED';
	public const ERROR_CODE_SIZE_LIMIT_EXCEEDED = 'SIGN_HAND_OUT_ARCHIVE_SIZE_LIMIT_EXCEEDED';
	public const ERROR_CODE_ZIP_NOT_AVAILABLE = 'ZIP_NOT_AVAILABLE';
	public const MAX_ARCHIVE_SIZE_BYTES = 536_870_912;

	private const ARCHIVE_EXTENSION = '.zip';
	private const ARCHIVE_MIME = 'application/zip';
	private const FALLBACK_ARCHIVE_NAME = 'documents';
	private const FALLBACK_FOLDER_NAME = 'employee';
	private const NAME_SEPARATOR = '. ';
	private const MAX_SELECTED_FILE_COUNT = 1000;
	private const MAX_OPERATION_FILE_COUNT = 100_000;
	private const MEMBER_BATCH_SIZE = 500;

	public function __construct(
		private readonly ServiceDocumentService $serviceDocumentService,
		private readonly KitMetadataService $metadataService,
		private readonly MemberRepository $memberRepository,
		private readonly EntityFileRepository $entityFileRepository,
		private readonly FileRepository $fileRepository,
		private readonly IssuedFileService $issuedFileService,
		private readonly HandOutRepository $handOutRepository,
		private readonly int $maxArchiveSizeBytes = self::MAX_ARCHIVE_SIZE_BYTES,
	)
	{
	}

	/**
	 * @return Main\Result data: `fileId` and `fileName`
	 */
	public function build(HandOut $handOut): Main\Result
	{
		$result = new Main\Result();
		if ($handOut->getId() < 1)
		{
			return $result->addError(new Error('Hand-out operation is not saved'));
		}

		$expectedDocumentCount = $this->getExpectedDocumentCount($handOut);
		if ($expectedDocumentCount === null)
		{
			return $this->noSnapshotsResult();
		}
		if ($handOut->documentCount > self::MAX_OPERATION_FILE_COUNT)
		{
			return $this->fileLimitResult();
		}

		$metadata = $this->metadataService->get($handOut);
		$documentIds = array_values(array_unique(array_filter(
			array_map('intval', array_keys($metadata['documentTitlesById'])),
			static fn(int $documentId): bool => $documentId > 0,
		)));
		if (count($documentIds) !== $expectedDocumentCount)
		{
			return $this->noSnapshotsResult();
		}

		$archive = $this->createArchive(
			$handOut,
			$this->iterateOperationSnapshotBatches($handOut, $documentIds, $expectedDocumentCount),
			$metadata,
		);
		if (!$archive instanceof IssuedFileDownloadResult)
		{
			return $archive;
		}

		$file = new Item\Fs\File(name: $archive->fileName, type: self::ARCHIVE_MIME);
		try
		{
			$saveResult = $this->fileRepository->putFromPath($file, (string)$archive->archivePath);
		}
		finally
		{
			Main\IO\File::deleteFile((string)$archive->archivePath);
		}
		if (!$saveResult->isSuccess())
		{
			return $result->addErrors($saveResult->getErrors());
		}

		if ($file->id === null)
		{
			return $result->addError(new Error('Archive is saved without an identifier'));
		}

		return $result->setData(['fileId' => $file->id, 'fileName' => $archive->fileName]);
	}

	/**
	 * Builds a temporary archive containing every snapshot of the selected recipients.
	 *
	 * @return Main\Result|IssuedFileDownloadResult
	 */
	public function createForItems(
		HandOut $handOut,
		HandOutItemCollection $items,
	): Main\Result|IssuedFileDownloadResult
	{
		if ($handOut->getId() < 1 || $items->isEmpty())
		{
			return $this->noSnapshotsResult();
		}

		$selectedUserIds = [];
		foreach ($items as $item)
		{
			if ($item->getId() < 1 || $item->handOutId !== $handOut->getId() || $item->userId < 1)
			{
				return $this->noSnapshotsResult();
			}

			$selectedUserIds[$item->userId] = true;
		}

		$userIds = array_keys($selectedUserIds);
		$expectedDocumentCount = $this->getExpectedDocumentCount($handOut);
		if ($expectedDocumentCount === null)
		{
			return $this->noSnapshotsResult();
		}
		if ($expectedDocumentCount * count($userIds) > self::MAX_SELECTED_FILE_COUNT)
		{
			return $this->fileLimitResult();
		}

		$snapshots = $this->serviceDocumentService->listIssuedSnapshotMembersForHandOut($handOut, $userIds);
		$documentIds = $snapshots['documentIds'];
		if (
			count($documentIds) !== $expectedDocumentCount
			|| count(array_unique($documentIds)) !== $expectedDocumentCount
		)
		{
			return $this->noSnapshotsResult();
		}
		$invalidUserIds = array_fill_keys($snapshots['invalidUserIds'], true);
		$memberIdsByUser = [];
		$allMemberIds = [];
		foreach ($userIds as $userId)
		{
			$memberIdsByDocument = $snapshots['memberIdsByUser'][$userId] ?? [];
			if (isset($invalidUserIds[$userId]) || count($memberIdsByDocument) !== count($documentIds))
			{
				return $this->noSnapshotsResult();
			}

			foreach ($documentIds as $documentId)
			{
				$memberId = $memberIdsByDocument[$documentId] ?? null;
				if ($memberId === null)
				{
					return $this->noSnapshotsResult();
				}
				$memberIdsByUser[$userId][$documentId] = $memberId;
				$allMemberIds[] = $memberId;
			}
		}
		if (count(array_unique($allMemberIds)) !== count($allMemberIds))
		{
			return $this->noSnapshotsResult();
		}

		return $this->createArchive(
			$handOut,
			$this->splitMemberIdsByUser($memberIdsByUser),
			$this->metadataService->get($handOut),
			requireEveryMember: true,
		);
	}

	/**
	 * The operation plan is immutable. Reading current templates here would drop a document after its
	 * template is deleted, while the service document and the issued copies remain part of the hand-out.
	 */
	private function getExpectedDocumentCount(HandOut $handOut): ?int
	{
		$templateIds = array_values(array_unique(array_filter(
			array_map('intval', $handOut->templateIds),
			static fn(int $templateId): bool => $templateId > 0,
		)));
		if (
			$templateIds === []
			|| $handOut->recipientCount < 1
			|| $handOut->documentCount < 1
			|| $handOut->documentCount % $handOut->recipientCount !== 0
		)
		{
			return null;
		}

		$documentCountPerRecipient = intdiv($handOut->documentCount, $handOut->recipientCount);

		return $documentCountPerRecipient === count($templateIds) ? $documentCountPerRecipient : null;
	}

	/**
	 * @param list<int> $documentIds
	 * @return iterable<array<int, array<int, int>>>
	 */
	private function iterateOperationSnapshotBatches(
		HandOut $handOut,
		array $documentIds,
		int $documentCountPerRecipient,
	): iterable
	{
		$recipientBatchSize = max(1, intdiv(self::MEMBER_BATCH_SIZE, $documentCountPerRecipient));
		$afterId = 0;
		do
		{
			$items = $this->handOutRepository->listItemsPage(
				$handOut->getId(),
				$recipientBatchSize,
				$afterId,
			);
			if ($items->isEmpty())
			{
				break;
			}

			$userIds = [];
			$nextAfterId = $afterId;
			foreach ($items as $item)
			{
				$nextAfterId = max($nextAfterId, $item->getId());
				if ($item->userId > 0)
				{
					$userIds[$item->userId] = true;
				}
			}
			if ($nextAfterId <= $afterId)
			{
				break;
			}
			$afterId = $nextAfterId;

			if ($userIds !== [])
			{
				$snapshots = $this->serviceDocumentService->listIssuedSnapshotMembersByDocumentIds(
					$documentIds,
					array_keys($userIds),
				);
				yield $snapshots['memberIdsByUser'];
			}
		}
		while (count($items) === $recipientBatchSize);
	}

	/**
	 * @param array<int, array<int, int>> $memberIdsByUser
	 * @return iterable<array<int, array<int, int>>>
	 */
	private function splitMemberIdsByUser(array $memberIdsByUser): iterable
	{
		$batch = [];
		$batchSize = 0;
		foreach ($memberIdsByUser as $userId => $memberIdsByDocument)
		{
			foreach (array_chunk($memberIdsByDocument, self::MEMBER_BATCH_SIZE, true) as $memberIdsChunk)
			{
				$chunkSize = count($memberIdsChunk);
				if ($batch !== [] && $batchSize + $chunkSize > self::MEMBER_BATCH_SIZE)
				{
					yield $batch;
					$batch = [];
					$batchSize = 0;
				}

				$batch[(int)$userId] = ($batch[(int)$userId] ?? []) + $memberIdsChunk;
				$batchSize += $chunkSize;
			}
		}

		if ($batch !== [])
		{
			yield $batch;
		}
	}

	/**
	 * @param iterable<array<int, array<int, int>>> $memberBatches
	 * @param array{title: string, documentTitles: list<string>, documentTitlesById: array<int, string>} $metadata
	 */
	private function createArchive(
		HandOut $handOut,
		iterable $memberBatches,
		array $metadata,
		bool $requireEveryMember = false,
	): Main\Result|IssuedFileDownloadResult
	{
		if (!class_exists(\ZipArchive::class))
		{
			return (new Main\Result())->addError(new Error(
				'ZipArchive is not available',
				self::ERROR_CODE_ZIP_NOT_AVAILABLE,
			));
		}

		$fileName = $this->makeArchiveName($metadata['title'], $handOut);
		$zipPath = \CTempFile::GetFileName('hand_out_' . $handOut->getId() . self::ARCHIVE_EXTENSION);
		(new Main\IO\Directory(Main\IO\Path::getDirectory($zipPath)))->create();
		$zip = $this->createZipArchive();
		if ($zip->open($zipPath, \ZipArchive::CREATE) !== true)
		{
			Main\IO\File::deleteFile($zipPath);

			return (new Main\Result())->addError(new Error('Failed to create archive', 'ZIP_CREATE_ERROR'));
		}

		$added = 0;
		$archiveSize = 0;
		$usedFolders = [];
		try
		{
			foreach ($memberBatches as $memberIdsByUser)
			{
				foreach ($this->splitMemberIdsByUser($memberIdsByUser) as $memberBatch)
				{
					$batchResult = $this->addMemberBatch(
						$zip,
						$handOut,
						$memberBatch,
						$metadata,
						$usedFolders,
						$archiveSize,
						$added,
						$requireEveryMember,
					);
					if (!$batchResult->isSuccess())
					{
						return $this->abortZipWithErrors($zip, $zipPath, $batchResult);
					}
				}
			}

			if ($added === 0)
			{
				$zip->close();
				Main\IO\File::deleteFile($zipPath);

				return $this->noSnapshotsResult();
			}

			if (!$zip->close())
			{
				Main\IO\File::deleteFile($zipPath);

				return (new Main\Result())->addError(new Error('Failed to close archive', 'ZIP_CLOSE_ERROR'));
			}
		}
		catch (Throwable $exception)
		{
			$zip->close();
			Main\IO\File::deleteFile($zipPath);

			throw $exception;
		}

		return IssuedFileDownloadResult::createForArchive($zipPath, $fileName);
	}

	/**
	 * @param array<int, array<int, int>> $memberIdsByUser
	 * @param array{title: string, documentTitles: list<string>, documentTitlesById: array<int, string>} $metadata
	 * @param array<string, true> $usedFolders
	 */
	private function addMemberBatch(
		\ZipArchive $zip,
		HandOut $handOut,
		array $memberIdsByUser,
		array $metadata,
		array &$usedFolders,
		int &$archiveSize,
		int &$added,
		bool $requireEveryMember,
	): Main\Result
	{
		$result = new Main\Result();
		$allMemberIds = [];
		foreach ($memberIdsByUser as $memberIdsByDocument)
		{
			array_push($allMemberIds, ...array_values($memberIdsByDocument));
		}
		$memberIds = array_values(array_unique($allMemberIds));
		if ($memberIds === [])
		{
			return $result;
		}
		if ($requireEveryMember && count($memberIds) !== count($allMemberIds))
		{
			return $this->noSnapshotsResult();
		}

		$membersById = [];
		foreach ($this->memberRepository->listByIds($memberIds) as $member)
		{
			if ($member->id !== null)
			{
				$membersById[$member->id] = $member;
			}
		}
		if ($requireEveryMember && count($membersById) !== count($memberIds))
		{
			return $this->noSnapshotsResult();
		}

		$fileIdsByMember = [];
		$membersWithDuplicateFiles = [];
		foreach ($this->entityFileRepository->listByEntityIdsAndCode(
			EntityType::MEMBER,
			$memberIds,
			EntityFileCode::ISSUED,
		) as $entityFile)
		{
			if ($entityFile->fileId > 0)
			{
				if (isset($fileIdsByMember[$entityFile->entityId]))
				{
					$membersWithDuplicateFiles[$entityFile->entityId] = true;
				}
				$fileIdsByMember[$entityFile->entityId] = $entityFile->fileId;
			}
		}
		if ($requireEveryMember && (count($fileIdsByMember) !== count($memberIds) || $membersWithDuplicateFiles !== []))
		{
			return $this->noSnapshotsResult();
		}
		if ($fileIdsByMember === [])
		{
			return $result;
		}

		$fileIds = array_values(array_unique($fileIdsByMember));
		$filesById = [];
		foreach ($this->fileRepository->listByIds($fileIds) as $file)
		{
			if ($file->id !== null)
			{
				$filesById[$file->id] = $file;
			}
		}
		if (count($filesById) !== count($fileIds))
		{
			return $this->fileNotFoundResult();
		}

		$batchSize = 0;
		foreach ($fileIdsByMember as $fileId)
		{
			$batchSize += max(0, (int)$filesById[$fileId]->size);
		}
		if ($archiveSize + $batchSize > $this->maxArchiveSizeBytes)
		{
			return (new Main\Result())->addError(new Error(
				'Archive size limit is exceeded',
				self::ERROR_CODE_SIZE_LIMIT_EXCEEDED,
			));
		}

		$fileSourcesById = $this->fileRepository->listDownloadSourcesByIds($fileIds);
		$groupArchive = $handOut->recipientCount > 1;
		foreach ($memberIdsByUser as $userId => $recipientMemberIds)
		{
			$folder = '';
			if ($groupArchive)
			{
				$folder = $this->makeFolderName(
					$recipientMemberIds,
					$membersById,
					(int)$userId,
					$usedFolders,
				);
				$usedFolders[Filename::entryKey($folder)] = true;
			}

			$usedEntryNames = [];
			foreach ($recipientMemberIds as $documentId => $memberId)
			{
				$fileId = $fileIdsByMember[$memberId] ?? null;
				if ($fileId === null)
				{
					continue;
				}

				$fileSource = $fileSourcesById[$fileId] ?? null;
				$sourcePath = $fileSource['path'] ?? null;
				if (!$sourcePath || !Main\IO\File::isFileExists($sourcePath))
				{
					return $this->fileNotFoundResult();
				}

				$entryName = Filename::resolveUnique(
					$this->issuedFileService->makeDownloadName(
						$metadata['documentTitlesById'][$documentId] ?? null,
						$fileSource['name'] ?? null,
					),
					$usedEntryNames,
				);
				$usedEntryNames[Filename::entryKey($entryName)] = true;
				$archivePath = $folder === '' ? $entryName : $folder . '/' . $entryName;
				if (!$zip->addFile($sourcePath, $archivePath))
				{
					return (new Main\Result())->addError(new Error(
						'Failed to add file to archive',
						'ZIP_ADD_FILE_ERROR',
					));
				}

				$zip->setCompressionName($archivePath, \ZipArchive::CM_STORE);
				$archiveSize += max(0, (int)$filesById[$fileId]->size);
				$added++;
			}
		}

		return $result;
	}

	protected function createZipArchive(): \ZipArchive
	{
		return new \ZipArchive();
	}

	/**
	 * @param list<int> $memberIds
	 * @param array<int, Item\Member> $membersById
	 * @param array<string, true> $usedFolders
	 */
	private function makeFolderName(array $memberIds, array $membersById, int $userId, array $usedFolders): string
	{
		$name = '';
		foreach ($memberIds as $memberId)
		{
			$name = trim((string)($membersById[$memberId]->name ?? ''));
			if ($name !== '')
			{
				break;
			}
		}

		$name = Request\File::sanitizeFilename($name) ?? '';
		$name = Filename::forFileSystem($name === '' ? self::FALLBACK_FOLDER_NAME . ' ' . $userId : $name);

		return Filename::resolveUnique($name, $usedFolders);
	}

	private function makeArchiveName(string $title, HandOut $handOut): string
	{
		$title = Request\File::sanitizeFilename($title) ?? '';
		$title = $title === '' ? self::FALLBACK_ARCHIVE_NAME : $title;
		$name = $title . self::NAME_SEPARATOR . $handOut->queuedAt->format('d.m.Y') . self::ARCHIVE_EXTENSION;

		return Filename::forFileSystem($name);
	}

	private function noSnapshotsResult(): Main\Result
	{
		return (new Main\Result())->addError(new Error('Operation has no snapshots', self::ERROR_CODE_NO_SNAPSHOTS));
	}

	private function fileLimitResult(): Main\Result
	{
		return (new Main\Result())->addError(new Error(
			'Archive has too many files',
			self::ERROR_CODE_FILE_LIMIT_EXCEEDED,
		));
	}

	private function fileNotFoundResult(): Main\Result
	{
		return (new Main\Result())->addError(new Error(
			'Issued file not found',
			self::ERROR_CODE_FILE_NOT_FOUND,
		));
	}

	private function abortZipWithErrors(\ZipArchive $zip, string $zipPath, Main\Result $result): Main\Result
	{
		$zip->close();
		Main\IO\File::deleteFile($zipPath);

		return $result;
	}
}
