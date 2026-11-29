<?php

namespace Bitrix\Sign\Service\B2e\MyDocuments;

use Bitrix\Main;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Item;
use Bitrix\Sign\Item\MyDocumentsGrid\File as GridFile;
use Bitrix\Sign\Item\MyDocumentsGrid\RowFiles;
use Bitrix\Sign\Item\Sign\ArchiveEntry;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\Service\B2e\MyDocuments\BulkDownloadResult;
use Bitrix\Sign\Result\Service\Sign\CreateFileArchiveResult;
use Bitrix\Sign\Service\B2e\MyDocumentsGrid\SignedFileService;
use Bitrix\Sign\Service\Container;
use Bitrix\Sign\Service\Sign\FileArchiveService;
use Bitrix\Sign\Service\Sign\MemberService;
use Bitrix\Sign\Type\DocumentScenario;
use Bitrix\Sign\Type\DocumentStatus;
use Bitrix\Sign\Type\Member\Role;
use Bitrix\Sign\Type\MemberStatus;
use Bitrix\Sign\Type\MyDocumentsGrid\DownloadFormat;
use Bitrix\Sign\Util\Filename;
use Bitrix\Sign\Util\Request;

/**
 * Serves signed or print-version files for a set of My Documents member rows as one archive
 * (or a single file). Access is rebuilt from participation; signed URLs are never followed.
 */
final class BulkDownloadService
{
	public const DOCUMENTS_LIMIT = 50;
	public const MEMBERS_IN_SET_LIMIT = 200;
	public const TOTAL_SIZE_LIMIT_BYTES = 300 * 1024 * 1024;

	public const ERROR_CODE_MEMBER_IDS_INVALID = 'MEMBER_IDS_INVALID';
	public const ERROR_CODE_INVALID_FORMAT = 'INVALID_FORMAT';
	public const ERROR_CODE_LIMIT_EXCEEDED = 'BULK_DOWNLOAD_LIMIT_EXCEEDED';
	public const ERROR_CODE_SIZE_LIMIT_EXCEEDED = 'BULK_DOWNLOAD_SIZE_LIMIT_EXCEEDED';
	public const ERROR_CODE_NOTHING_TO_DOWNLOAD = 'BULK_DOWNLOAD_NOTHING_TO_DOWNLOAD';

	private readonly MemberRepository $memberRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly MemberService $memberService;
	private readonly SignedFileService $signedFileService;
	private readonly FileRepository $fileRepository;
	private readonly FileArchiveService $fileArchiveService;

	public function __construct(
		?MemberRepository $memberRepository = null,
		?DocumentRepository $documentRepository = null,
		?MemberService $memberService = null,
		?SignedFileService $signedFileService = null,
		?FileRepository $fileRepository = null,
		?FileArchiveService $fileArchiveService = null,
	)
	{
		$container = Container::instance();
		$this->memberRepository = $memberRepository ?? $container->getMemberRepository();
		$this->documentRepository = $documentRepository ?? $container->getDocumentRepository();
		$this->memberService = $memberService ?? $container->getMemberService();
		$this->signedFileService = $signedFileService ?? $container->getMyDocumentsGridSignedFileService();
		$this->fileRepository = $fileRepository ?? $container->getFileRepository();
		$this->fileArchiveService = $fileArchiveService ?? $container->getSignFileArchiveService();
	}

	/**
	 * @param list<mixed> $memberIds
	 */
	public function download(array $memberIds, string $formatValue, int $currentUserId): Main\Result|BulkDownloadResult
	{
		if ($currentUserId < 1)
		{
			return (new Main\Result())->addError(new Error('User not found', 'USER_NOT_FOUND'));
		}

		$format = DownloadFormat::tryFrom($formatValue);
		if ($format === null)
		{
			return (new Main\Result())->addError(new Error(
				(string)Loc::getMessage('SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_INVALID_FORMAT'),
				self::ERROR_CODE_INVALID_FORMAT,
			));
		}

		if (count($memberIds) > self::MEMBERS_IN_SET_LIMIT)
		{
			return (new Main\Result())->addError($this->createLimitError());
		}

		$normalizedIds = $this->normalizeMemberIds($memberIds);
		if ($normalizedIds === [])
		{
			return (new Main\Result())->addError(new Error(
				(string)Loc::getMessage('SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_MEMBER_IDS_INVALID'),
				self::ERROR_CODE_MEMBER_IDS_INVALID,
			));
		}

		if (count($normalizedIds) > self::MEMBERS_IN_SET_LIMIT)
		{
			return (new Main\Result())->addError($this->createLimitError());
		}

		$membersById = [];
		foreach ($this->memberRepository->listByIds($normalizedIds, loadEntityNames: false) as $member)
		{
			$membersById[(int)$member->id] = $member;
		}

		$documentIds = [];
		foreach ($membersById as $member)
		{
			if ($member->documentId !== null)
			{
				$documentIds[(int)$member->documentId] = (int)$member->documentId;
			}
		}

		$documentsById = [];
		if ($documentIds !== [])
		{
			foreach ($this->documentRepository->listByIds(array_values($documentIds)) as $document)
			{
				$documentsById[(int)$document->id] = $document;
			}
		}

		$allowed = [];
		$skippedCount = 0;
		foreach ($normalizedIds as $memberId)
		{
			$member = $membersById[$memberId] ?? null;
			$document = $member?->documentId === null ? null : ($documentsById[(int)$member->documentId] ?? null);
			if ($member === null || $document === null)
			{
				$skippedCount++;
				continue;
			}

			if (!DocumentScenario::isB2EScenario($document->scenario))
			{
				$skippedCount++;
				continue;
			}

			if (!$this->memberService->isUserLinksWithMember($member, $document, $currentUserId))
			{
				$skippedCount++;
				continue;
			}

			$allowed[$memberId] = ['member' => $member, 'document' => $document];
		}

		if (count($allowed) > self::DOCUMENTS_LIMIT)
		{
			return (new Main\Result())->addError($this->createLimitError());
		}

		if ($allowed === [])
		{
			return (new Main\Result())->addError(new Error(
				(string)Loc::getMessage('SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_NOTHING_TO_DOWNLOAD'),
				self::ERROR_CODE_NOTHING_TO_DOWNLOAD,
			));
		}

		$rowFilesByMemberId = $this->resolveRowFiles($allowed);
		$entries = [];
		foreach ($allowed as $memberId => $item)
		{
			$rowFiles = $rowFilesByMemberId[$memberId] ?? new RowFiles();
			$gridFile = $this->pickFile($rowFiles, $format);
			if ($gridFile?->fileId === null || $gridFile->fileId < 1)
			{
				$skippedCount++;
				continue;
			}

			$entries[] = [
				'fileId' => (int)$gridFile->fileId,
				'ext' => (string)($gridFile->ext ?? ''),
				'title' => (string)($item['document']->title ?? ''),
			];
		}

		if ($entries === [])
		{
			return (new Main\Result())->addError(new Error(
				(string)Loc::getMessage('SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_NOTHING_TO_DOWNLOAD'),
				self::ERROR_CODE_NOTHING_TO_DOWNLOAD,
			));
		}

		$fileIds = array_column($entries, 'fileId');
		$sizesById = [];
		foreach ($this->fileRepository->listByIds($fileIds) as $fsFile)
		{
			$sizesById[(int)$fsFile->id] = max(0, (int)$fsFile->size);
		}

		$totalSize = 0;
		foreach ($entries as $entry)
		{
			$totalSize += $sizesById[$entry['fileId']] ?? 0;
		}
		if ($totalSize > self::TOTAL_SIZE_LIMIT_BYTES)
		{
			return (new Main\Result())->addError($this->createSizeLimitError());
		}

		if (count($entries) === 1)
		{
			$entry = $entries[0];
			$fileName = $this->buildDownloadFileName($entry['title'], $entry['ext'], $entry['fileId']);

			return BulkDownloadResult::createForFile($entry['fileId'], $fileName, $skippedCount);
		}

		$archiveEntries = [];
		foreach ($entries as $entry)
		{
			$archiveEntries[] = new ArchiveEntry(
				$entry['fileId'],
				$this->buildDownloadFileName($entry['title'], $entry['ext'], $entry['fileId']),
			);
		}

		$archiveTitle = (string)Loc::getMessage('SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ARCHIVE_TITLE');
		$archiveResult = $this->fileArchiveService->createFromEntries(
			$archiveEntries,
			$archiveTitle !== '' ? $archiveTitle : 'documents',
			'my_documents_bulk',
		);
		if (!$archiveResult instanceof CreateFileArchiveResult)
		{
			return $archiveResult;
		}

		return BulkDownloadResult::createForArchive(
			$archiveResult->filePath,
			$archiveResult->fileName,
			$skippedCount,
		);
	}

	/**
	 * @param array<int, array{member: Item\Member, document: Item\Document}> $allowed
	 * @return array<int, RowFiles>
	 */
	private function resolveRowFiles(array $allowed): array
	{
		$roleMembersByDocument = $this->loadFromEmployeeRoleMembers($allowed);
		$fileMemberIds = [];
		foreach ($allowed as $memberId => $item)
		{
			$fileMemberIds[$memberId] = $memberId;
			$document = $item['document'];
			if ($document->isInitiatedByEmployee() && DocumentStatus::isFinalByDocument($document))
			{
				foreach ($roleMembersByDocument[(int)$document->id] ?? [] as $roleMember)
				{
					$fileMemberIds[(int)$roleMember->id] = (int)$roleMember->id;
				}
			}
		}

		$signedFiles = $this->signedFileService->listByMemberIds(array_values($fileMemberIds));
		$result = [];
		foreach ($allowed as $memberId => $item)
		{
			$member = $item['member'];
			$document = $item['document'];
			if ($document->isInitiatedByEmployee() && DocumentStatus::isFinalByDocument($document))
			{
				$result[$memberId] = $this->resolveFromEmployeeFiles(
					$member,
					$document,
					$signedFiles,
					$roleMembersByDocument[(int)$document->id] ?? [],
				);
				continue;
			}

			$result[$memberId] = $signedFiles[$memberId] ?? new RowFiles();
		}

		return $result;
	}

	/**
	 * @param array<int, array{member: Item\Member, document: Item\Document}> $allowed
	 * @return array<int, array<string, Item\Member>>
	 */
	private function loadFromEmployeeRoleMembers(array $allowed): array
	{
		$documentIds = [];
		foreach ($allowed as $item)
		{
			$document = $item['document'];
			$member = $item['member'];
			if (!$document->isInitiatedByEmployee() || !DocumentStatus::isFinalByDocument($document))
			{
				continue;
			}

			if (
				$member->role === Role::SIGNER
				|| ($member->status === MemberStatus::STOPPED && $document->status === DocumentStatus::STOPPED)
			)
			{
				$documentIds[(int)$document->id] = (int)$document->id;
			}
		}

		if ($documentIds === [])
		{
			return [];
		}

		$map = [];
		$roleMembers = $this->memberRepository->listByDocumentIdListAndRoles(
			array_values($documentIds),
			[Role::ASSIGNEE, Role::SIGNER],
			loadEntityNames: false,
		);
		foreach ($roleMembers as $roleMember)
		{
			if ($roleMember->documentId === null || $roleMember->role === null)
			{
				continue;
			}

			$known = $map[$roleMember->documentId][$roleMember->role] ?? null;
			if ($known === null || (int)$roleMember->id < (int)$known->id)
			{
				$map[$roleMember->documentId][$roleMember->role] = $roleMember;
			}
		}

		return $map;
	}

	/**
	 * Mirrors DataService::getFromEmployeeFileLink for the selected row member.
	 *
	 * @param array<int, RowFiles> $signedFiles
	 * @param array<string, Item\Member> $roleMembers
	 */
	private function resolveFromEmployeeFiles(
		Item\Member $myMemberInProcess,
		Item\Document $document,
		array $signedFiles,
		array $roleMembers,
	): RowFiles
	{
		if ($myMemberInProcess->role === Role::SIGNER)
		{
			$assigneeFiles = $this->getFileData($roleMembers[Role::ASSIGNEE] ?? null, $signedFiles);
			if ($assigneeFiles->signed !== null)
			{
				return $assigneeFiles;
			}

			return $this->getFileData($roleMembers[Role::SIGNER] ?? null, $signedFiles);
		}

		if ($myMemberInProcess->status === MemberStatus::STOPPED && $document->status === DocumentStatus::STOPPED)
		{
			return $this->getFileData($roleMembers[Role::SIGNER] ?? null, $signedFiles);
		}

		if ($myMemberInProcess->role === Role::ASSIGNEE)
		{
			return new RowFiles();
		}

		return new RowFiles();
	}

	/**
	 * @param array<int, RowFiles> $signedFiles
	 */
	private function getFileData(?Item\Member $member, array $signedFiles): RowFiles
	{
		if ($member?->id === null)
		{
			return new RowFiles();
		}

		return $signedFiles[(int)$member->id] ?? new RowFiles();
	}

	private function pickFile(RowFiles $rowFiles, DownloadFormat $format): ?GridFile
	{
		return match ($format)
		{
			DownloadFormat::PRINT_VERSION => $rowFiles->printVersion,
			DownloadFormat::SIGNED => $rowFiles->signed,
		};
	}

	private function buildDownloadFileName(string $title, string $ext, int $fileId): string
	{
		$defaultName = 'document_' . $fileId . ($ext !== '' ? '.' . $ext : '');
		$composed = Filename::compose($defaultName, $title !== '' ? $title : null);
		$sanitized = Request\File::sanitizeFilename($composed) ?? Request\File::getRandomName();

		return Filename::forFileSystem($sanitized);
	}

	/**
	 * @param list<mixed> $memberIds
	 * @return list<int>
	 */
	private function normalizeMemberIds(array $memberIds): array
	{
		$normalized = [];
		foreach ($memberIds as $memberId)
		{
			if (is_int($memberId) && $memberId > 0)
			{
				$normalized[$memberId] = $memberId;
				continue;
			}

			if (is_string($memberId) && preg_match('/^\d+$/D', $memberId) === 1)
			{
				$id = (int)$memberId;
				if ($id > 0)
				{
					$normalized[$id] = $id;
				}
			}
		}

		return array_values($normalized);
	}

	private function createLimitError(): Error
	{
		return new Error(
			(string)Loc::getMessage(
				'SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_LIMIT_EXCEEDED',
				['#LIMIT#' => (string)self::DOCUMENTS_LIMIT],
			),
			self::ERROR_CODE_LIMIT_EXCEEDED,
		);
	}

	private function createSizeLimitError(): Error
	{
		return new Error(
			(string)Loc::getMessage(
				'SIGN_SERVICE_B2E_MY_DOCUMENTS_BULK_DOWNLOAD_ERROR_SIZE_LIMIT_EXCEEDED',
				['#LIMIT#' => (string)(int)(self::TOTAL_SIZE_LIMIT_BYTES / 1024 / 1024)],
			),
			self::ERROR_CODE_SIZE_LIMIT_EXCEEDED,
		);
	}
}
