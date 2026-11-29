<?php

namespace Bitrix\Sign\Controllers\V1\Document;

use Bitrix\Main;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sign\Engine\Controller;
use Bitrix\Sign\Operation\HandOut\ResolveIssuedFileDownload;
use Bitrix\Sign\Result\HandOut\IssuedFileDownloadResult;
use Bitrix\Sign\Type\HandOut\IssuedFileSubject;

/**
 * Download of a copy handed out to an employee: one document of theirs, or the whole kit as an archive.
 *
 * The link is opened by a plain navigation of the browser, so the checks of the content type and of the
 * token are off here the way they are off on the download of a signed document. Unlike that surface,
 * the signature of a link carries the employee it was issued for, and every request asks the subject
 * whether the current user belongs to it - see `ResolveIssuedFileDownload`.
 *
 * Every refusal reaches the employee as a phrase and not as a code: the answer of this action is what a
 * person sees in the tab they were taken to, most often after the button on a file that is no longer
 * there.
 */
final class IssuedFile extends Controller
{
	private const ERROR_PHRASES = [
		ResolveIssuedFileDownload::ERROR_NOT_FOUND => 'ERROR_NOT_FOUND',
		ResolveIssuedFileDownload::ERROR_ACCESS_DENIED => 'ERROR_ACCESS_DENIED',
		ResolveIssuedFileDownload::ERROR_SUBJECT_UNAVAILABLE => 'ERROR_SUBJECT_UNAVAILABLE',
	];

	private const ARCHIVE_CONTENT_TYPE = 'application/zip';

	public function configureActions(): array
	{
		$actionsConfiguration = parent::configureActions();
		$actionsConfiguration['download']['-prefilters'] = [
			Main\Engine\ActionFilter\ContentType::class,
			Main\Engine\ActionFilter\Csrf::class,
		];

		return $actionsConfiguration;
	}

	public function downloadAction(
		string $subject,
		int $subjectId,
		string $sign,
	): Main\Engine\Response\BFile | Main\Engine\Response\File | array
	{
		$subjectType = IssuedFileSubject::tryFrom($subject);
		if ($subjectType === null)
		{
			$this->addLocalizedError(ResolveIssuedFileDownload::ERROR_NOT_FOUND);

			return [];
		}

		$result = (new ResolveIssuedFileDownload(
			$subjectType,
			$subjectId,
			$sign,
			(int)CurrentUser::get()->getId(),
		))->launch();

		if (!$result instanceof IssuedFileDownloadResult)
		{
			foreach ($result->getErrors() as $error)
			{
				$this->addLocalizedError((string)$error->getCode());
			}

			return [];
		}

		if ($result->isArchive())
		{
			return (new Main\Engine\Response\File(
				(string)$result->archivePath,
				$result->fileName,
				self::ARCHIVE_CONTENT_TYPE,
			))->showInline(false);
		}

		return Main\Engine\Response\BFile::createByFileId((int)$result->fileId, $result->fileName)
			->showInline(false)
		;
	}

	private function addLocalizedError(string $code): void
	{
		$phrase = self::ERROR_PHRASES[$code] ?? self::ERROR_PHRASES[ResolveIssuedFileDownload::ERROR_NOT_FOUND];

		$this->addError(new Main\Error(
			(string)Loc::getMessage('SIGN_CONTROLLERS_V1_DOCUMENT_ISSUED_FILE_' . $phrase),
			$code,
		));
	}
}
