<?php

namespace Bitrix\Sign\Service\HandOut;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\HandOut\HandOut;
use Bitrix\Sign\Item\HandOut\HandOutItem;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Util\Filename;
use Bitrix\Sign\Util\Request;

/**
 * The kit of one recipient, packed out of their snapshots on every request.
 *
 * Separate files and not one merged PDF (AC-035): what was handed out are documents, and they stay
 * documents inside the archive. The archive itself is never stored (AC-039) - it would be a second
 * thing to keep immutable, while the snapshots behind it already are - so it is built into a temporary
 * file the request serves and the platform cleans up afterwards.
 *
 * One recipient means no folders inside: folders per employee belong to the archive of the whole
 * operation, which is the subject of the neighbouring subfeature.
 */
class RecipientKitArchiveService
{
	public const ERROR_CODE_NO_SNAPSHOTS = 'SIGN_HAND_OUT_ARCHIVE_NO_SNAPSHOTS';
	public const ERROR_CODE_FILE_NOT_FOUND = 'SIGN_HAND_OUT_ARCHIVE_FILE_NOT_FOUND';

	private const FALLBACK_ARCHIVE_NAME = 'documents';
	private const ARCHIVE_EXTENSION = '.zip';

	/** Between the name of the kit and the name of the employee it was handed out to (Q-4). */
	private const NAME_SEPARATOR = '. ';

	public function __construct(
		private readonly ServiceDocumentService $serviceDocumentService,
		private readonly EntityFileRepository $entityFileRepository,
		private readonly IssuedFileService $issuedFileService,
		private readonly HandOutTemplateService $templateService,
	)
	{
	}

	/**
	 * @return Main\Result|IssuedFileDownloadResult the path of the built archive and the name it is
	 *         served under, or the reason there is nothing to pack
	 */
	public function createForRecipient(HandOut $handOut, HandOutItem $item): Main\Result|IssuedFileDownloadResult
	{
		$result = new Main\Result();
		if ($handOut->id === null || $item->id === null || $item->handOutId !== $handOut->getId())
		{
			return $result->addError(new Error('Hand-out position belongs to another operation'));
		}

		if (!class_exists(\ZipArchive::class))
		{
			return $result->addError(new Error('ZipArchive is not available', 'ZIP_NOT_AVAILABLE'));
		}

		// the kit of the operation is read by the service that writes it: the archive shows the documents
		// in the order the templates were chosen, and a document whose template has since been deleted
		// after them - what was handed out belongs to the recipient and outlives the template it came from
		$documents = $this->serviceDocumentService->listKitComposition($handOut);
		if ($handOut->documentIds !== [])
		{
			$documents = array_values(array_filter(
				$documents,
				static fn(Item\Document $document): bool => $item->isDocumentResultSuccessful(
					(int)$document->createdFromDocumentId,
				),
			));
		}
		$members = $this->serviceDocumentService->listRecipientMembers(
			array_map(static fn(Item\Document $document): int => (int)$document->id, $documents),
			$item->userId,
		);
		$entries = $this->collectEntries($documents, $members);
		if ($entries === [])
		{
			return $result->addError(new Error('Recipient has no snapshots', self::ERROR_CODE_NO_SNAPSHOTS));
		}

		return $this->packEntries($entries, $this->makeArchiveName($handOut, $documents, $members), $item);
	}

	/**
	 * What of the kit this recipient actually holds. A document the queue has not reached yet simply has
	 * no snapshot and is left out: the archive is what was handed out, not what was planned.
	 *
	 * @param list<Item\Document> $documents
	 * @param array<int, Item\Member> $members member of the recipient by document identifier
	 *
	 * @return list<array{fileId: int, title: ?string}>
	 */
	private function collectEntries(array $documents, array $members): array
	{
		if ($members === [])
		{
			return [];
		}

		$fileIdsByMember = [];
		$entityFiles = $this->entityFileRepository->listByEntityIdsAndCode(
			EntityType::MEMBER,
			array_values(array_map(static fn(Item\Member $member): int => (int)$member->id, $members)),
			EntityFileCode::ISSUED,
		);
		foreach ($entityFiles as $entityFile)
		{
			if ($entityFile->fileId > 0)
			{
				$fileIdsByMember[$entityFile->entityId] = $entityFile->fileId;
			}
		}

		$entries = [];
		foreach ($documents as $document)
		{
			$member = $members[(int)$document->id] ?? null;
			$fileId = $member === null ? null : ($fileIdsByMember[(int)$member->id] ?? null);
			if ($fileId !== null)
			{
				$entries[] = ['fileId' => $fileId, 'title' => $document->title];
			}
		}

		return $entries;
	}

	/**
	 * @param list<array{fileId: int, title: ?string}> $entries
	 */
	private function packEntries(
		array $entries,
		string $archiveName,
		HandOutItem $item,
	): Main\Result|IssuedFileDownloadResult
	{
		$zipPath = \CTempFile::GetFileName('hand_out_kit_' . $item->getId() . self::ARCHIVE_EXTENSION);
		(new Main\IO\Directory(Main\IO\Path::getDirectory($zipPath)))->create();

		$zip = new \ZipArchive();
		if ($zip->open($zipPath, \ZipArchive::CREATE) !== true)
		{
			return (new Main\Result())->addError(new Error('Failed to create archive', 'ZIP_CREATE_ERROR'));
		}

		$usedNames = [];
		foreach ($entries as $entry)
		{
			$fileArray = \CFile::MakeFileArray($entry['fileId']);
			$absPath = $fileArray['tmp_name'] ?? null;
			if (!$absPath || !Main\IO\File::isFileExists($absPath))
			{
				return $this->abortZip($zip, $zipPath, 'Issued file not found', self::ERROR_CODE_FILE_NOT_FOUND);
			}

			$entryName = Filename::resolveUnique(
				$this->issuedFileService->makeDownloadName($entry['title'], $fileArray['name'] ?? null),
				$usedNames,
			);
			$usedNames[Filename::entryKey($entryName)] = true;
			if (!$zip->addFile($absPath, $entryName))
			{
				return $this->abortZip($zip, $zipPath, 'Failed to add file to archive', 'ZIP_ADD_FILE_ERROR');
			}

			// the entries are PDF and are compressed already: deflating them again costs the processor
			// time of the download and gives back almost nothing
			$zip->setCompressionName($entryName, \ZipArchive::CM_STORE);
		}

		$zip->close();

		return IssuedFileDownloadResult::createForArchive($zipPath, $archiveName);
	}

	/**
	 * Q-4: the kit gives the archive its name, and the employee it was handed out to follows. A kit
	 * assembled out of separate templates has no name of its own - there the first document of the kit
	 * stands for it.
	 *
	 * @param list<Item\Document> $documents
	 * @param array<int, Item\Member> $members
	 */
	private function makeArchiveName(HandOut $handOut, array $documents, array $members): string
	{
		$kitTitle = $this->templateService->resolveFolderTitle($handOut) ?? ($documents[0]->title ?? '');
		$parts = array_filter([
			Request\File::sanitizeFilename((string)$kitTitle),
			Request\File::sanitizeFilename($this->resolveRecipientName($members)),
		]);

		$name = implode(self::NAME_SEPARATOR, $parts);

		return Filename::forFileSystem(($name === '' ? self::FALLBACK_ARCHIVE_NAME : $name) . self::ARCHIVE_EXTENSION);
	}

	/**
	 * The name the recipient stands under on the documents themselves. `b_sign_member` has no column for
	 * one: the repository assembles it from the row of the employee every time a member is read, so the
	 * archive is named after the same person the copies are.
	 *
	 * @param array<int, Item\Member> $members
	 */
	private function resolveRecipientName(array $members): string
	{
		foreach ($members as $member)
		{
			$name = trim((string)$member->name);
			if ($name !== '')
			{
				return $name;
			}
		}

		return '';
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
