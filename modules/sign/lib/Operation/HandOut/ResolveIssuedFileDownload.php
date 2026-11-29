<?php

namespace Bitrix\Sign\Operation\HandOut;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Repository\EntityFileRepository;
use Bitrix\Sign\Repository\FileRepository;
use Bitrix\Sign\Repository\HandOut\HandOutRepository;
use Bitrix\Sign\Repository\MemberRepository;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Service;
use Bitrix\Sign\Type\EntityFileCode;
use Bitrix\Sign\Type\EntityType;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;

/**
 * What a link to a handed-out file opens, and whether it opens for the person who came with it.
 *
 * Two checks stand here and neither replaces the other. The signature says the link was issued for this
 * very user and this very subject; the subject itself is then asked whether the user belongs to it, so
 * that a link keeps working only while the employee is still on the document it points at. The second
 * check is also what makes the run-together form of the signed string safe: it is the subject, and not
 * the signature alone, that decides.
 *
 * Nothing here grants access on its own: a caller that has not checked the right of the current user
 * must not issue the link in the first place.
 */
final class ResolveIssuedFileDownload implements Contract\Operation
{
	public const ERROR_NOT_FOUND = 'SIGN_HAND_OUT_FILE_NOT_FOUND';
	public const ERROR_ACCESS_DENIED = 'SIGN_HAND_OUT_FILE_ACCESS_DENIED';
	public const ERROR_SUBJECT_UNAVAILABLE = 'SIGN_HAND_OUT_FILE_SUBJECT_UNAVAILABLE';

	private readonly MemberRepository $memberRepository;
	private readonly DocumentRepository $documentRepository;
	private readonly EntityFileRepository $entityFileRepository;
	private readonly FileRepository $fileRepository;
	private readonly HandOutRepository $handOutRepository;
	private readonly Service\Sign\Member\UserService $memberUserService;
	private readonly Service\HandOut\IssuedFileService $issuedFileService;
	private readonly Service\HandOut\RecipientKitArchiveService $archiveService;

	public function __construct(
		private readonly IssuedFileSubject $subject,
		private readonly int $subjectId,
		private readonly string $sign,
		private readonly int $userId,
	)
	{
		$container = Service\Container::instance();
		$this->memberRepository = $container->getMemberRepository();
		$this->documentRepository = $container->getDocumentRepository();
		$this->entityFileRepository = $container->getEntityFileRepository();
		$this->fileRepository = $container->getFileRepository();
		$this->handOutRepository = $container->getHandOutRepository();
		$this->memberUserService = $container->getSignMemberUserService();
		$this->issuedFileService = $container->getHandOutIssuedFileService();
		$this->archiveService = $container->getHandOutRecipientKitArchiveService();
	}

	public function launch(): Main\Result|IssuedFileDownloadResult
	{
		if (!GetIssuedFileUrl::verify($this->sign, $this->subject, $this->subjectId, $this->userId))
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Signature does not open this file');
		}

		return match ($this->subject)
		{
			IssuedFileSubject::ItemDocument => $this->resolveSnapshot(),
			IssuedFileSubject::Item => $this->resolveKit(),
			IssuedFileSubject::OperationItem => $this->resolveOperationItem(),
			IssuedFileSubject::Operation => $this->resolveOperation(),
		};
	}

	/**
	 * One snapshot, addressed by the member it was written for. A snapshot that is not there and a
	 * member that is not there answer alike: the existence of a copy of somebody else is not something
	 * the refusal is allowed to tell.
	 */
	private function resolveSnapshot(): Main\Result|IssuedFileDownloadResult
	{
		$member = $this->memberRepository->getById($this->subjectId);
		if ($member?->id === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Member not found');
		}

		if (!$this->memberUserService->checkAccessToMember($member, $this->userId))
		{
			return $this->refuse(self::ERROR_ACCESS_DENIED, 'Current user is not a member of the document');
		}

		$entityFile = $this->entityFileRepository->getOne(
			EntityType::MEMBER,
			(int)$member->id,
			EntityFileCode::ISSUED,
		);
		if ($entityFile === null || $entityFile->fileId <= 0)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Member has no issued file');
		}

		$file = $this->fileRepository->getById($entityFile->fileId);
		if ($file === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Issued file is gone');
		}

		$document = $this->documentRepository->getById($member->documentId);

		return IssuedFileDownloadResult::createForFile(
			$entityFile->fileId,
			$this->issuedFileService->makeDownloadName($document?->title, $file->name),
		);
	}

	/**
	 * The kit of one recipient, addressed by their position of the operation. The archive is packed for
	 * this request out of the snapshots the position holds.
	 */
	private function resolveKit(): Main\Result|IssuedFileDownloadResult
	{
		$item = $this->handOutRepository->getItemById($this->subjectId);
		if ($item === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out position not found');
		}

		if ($item->userId !== $this->userId)
		{
			return $this->refuse(self::ERROR_ACCESS_DENIED, 'Hand-out position belongs to another employee');
		}

		$handOut = $this->handOutRepository->getById($item->handOutId);
		if ($handOut === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out operation not found');
		}

		$archive = $this->archiveService->createForRecipient($handOut, $item);
		if ($archive instanceof IssuedFileDownloadResult)
		{
			return $archive;
		}

		// an empty kit and a file that has vanished from under it are one answer for the employee: there
		// is nothing to download any more
		return $this->refuse(self::ERROR_NOT_FOUND, 'Kit of the recipient cannot be packed');
	}

	/**
	 * The archive of one recipient as seen by the person who started the operation. The position alone
	 * grants nothing: its operation is loaded on every request and still has to belong to the current
	 * user.
	 */
	private function resolveOperationItem(): Main\Result|IssuedFileDownloadResult
	{
		$item = $this->handOutRepository->getItemById($this->subjectId);
		if ($item === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out position not found');
		}

		$handOut = $this->handOutRepository->getById($item->handOutId);
		if ($handOut === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out operation not found');
		}

		if ($handOut->createdById !== $this->userId)
		{
			return $this->refuse(self::ERROR_ACCESS_DENIED, 'Hand-out operation belongs to another user');
		}

		$archive = $this->archiveService->createForRecipient($handOut, $item);
		if ($archive instanceof IssuedFileDownloadResult)
		{
			return $archive;
		}

		return $this->refuse(self::ERROR_NOT_FOUND, 'Kit of the recipient cannot be packed');
	}

	private function resolveOperation(): Main\Result|IssuedFileDownloadResult
	{
		$handOut = $this->handOutRepository->getById($this->subjectId);
		if ($handOut === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Hand-out operation not found');
		}

		if ($handOut->createdById !== $this->userId)
		{
			return $this->refuse(self::ERROR_ACCESS_DENIED, 'Hand-out operation belongs to another user');
		}

		if ($handOut->archiveStatus !== ArchiveStatus::Ready || $handOut->archiveFileId === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Archive of the operation is not ready');
		}

		$file = $this->fileRepository->getById($handOut->archiveFileId);
		if ($file === null)
		{
			return $this->refuse(self::ERROR_NOT_FOUND, 'Archive of the operation is gone');
		}

		return IssuedFileDownloadResult::createForFile($handOut->archiveFileId, $file->name);
	}

	private function refuse(string $code, string $message): Main\Result
	{
		return (new Main\Result())->addError(new Main\Error($message, $code));
	}
}
