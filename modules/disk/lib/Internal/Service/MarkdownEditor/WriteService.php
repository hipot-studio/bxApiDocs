<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkSignature;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Uri;

/**
 * Writes the bytes the Markdown editor sent as a new version of the file, exactly as they came: a BOM, line ends,
 * tabs and trailing spaces are not touched.
 *
 * The write goes the default way of {@see File::addVersion()}, not as an editing session: the format policy and
 * the personal quota judge every write, and the versions of one author are joined by the rules of Disk. Under the
 * lock of the row of the object the editor is let once more, the own md session is touched or taken again, and
 * the content version has to be the one both the client and the session are based on - so nothing written by
 * another path meanwhile is overwritten.
 */
final class WriteService
{
	/** The codes of the refusals a save answers as they are; any other code of a step is a technical failure. */
	private const KNOWN_REFUSAL_CODES = [
		AccessResolver::ERROR_ACCESS_DENIED,
		AccessResolver::ERROR_FEATURE_DISABLED,
		SessionService::ERROR_SESSION_BUSY,
		SessionService::ERROR_CONTENT_CHANGED,
		SessionService::ERROR_SESSION_EXPIRED,
		ReadinessService::ERROR_TOO_LARGE,
		ReadinessService::ERROR_ENCODING_UNSUPPORTED,
		ReadinessService::ERROR_FILE_LOCKED,
		ReadinessService::ERROR_FORMAT_RESTRICTED,
		ReadinessService::ERROR_PERSONAL_QUOTA_EXCEEDED,
	];

	private const STAGE_ROOT_TRANSACTION_UNAVAILABLE = 'root_transaction_unavailable';
	private const STAGE_ADD_VERSION = 'add_version';
	private const STAGE_TOUCH_EMPTY = 'touch_empty';
	private const STAGE_TOUCH_UNKNOWN_CODE = 'touch_unknown_code';
	private const STAGE_TOUCH_FILE_NOT_LOADED = 'touch_file_not_loaded';
	private const STAGE_RELOAD_WRITTEN_FILE = 'reload_written_file';
	private const STAGE_REBASE_EMPTY = 'rebase_empty';
	private const STAGE_REBASE_UNKNOWN_CODE = 'rebase_unknown_code';
	private const STAGE_REBASE_NO_CONTEXT = 'rebase_no_context';
	private const STAGE_TRANSACTION_FAILED = 'transaction_failed';

	private readonly SessionService $sessions;
	private readonly ?AuditTransaction $transaction;
	private readonly AccessResolver $accessResolver;
	private readonly ReadinessService $readiness;
	private readonly \Closure $fileLoader;
	private readonly ContentStager $stager;
	private readonly WriteFailureLogger $logger;

	/**
	 * @param AuditTransaction|null $transaction null - a transaction of its own for every write
	 * @param callable(int, array): ?File|null $fileLoader loads the file by its id with the relations given
	 */
	public function __construct(
		?SessionService $sessions = null,
		?AuditTransaction $transaction = null,
		?AccessResolver $accessResolver = null,
		?ReadinessService $readiness = null,
		?callable $fileLoader = null,
		?ContentStager $stager = null,
		?WriteFailureLogger $logger = null,
	)
	{
		$this->sessions = $sessions ?? new SessionService();
		$this->transaction = $transaction;
		$this->accessResolver = $accessResolver ?? new AccessResolver();
		$this->readiness = $readiness ?? new ReadinessService($this->sessions);
		$this->fileLoader = $fileLoader !== null
			? \Closure::fromCallable($fileLoader)
			: static fn(int $id, array $with = []): ?File => File::loadById($id, $with)
		;
		$this->stager = $stager ?? new ContentStager();
		$this->logger = $logger ?? new WriteFailureLogger();
	}

	/**
	 * @param string $contentBase64 The full bytes of the file, base64.
	 * @return Result data: 'state' {@see SessionState}, 'revision' - {id, contentUrl, downloadUrl} of the head
	 *         revision with signed addresses.
	 */
	public function write(EditorIdentity $who, string $hash, int $baseVersion, string $contentBase64): Result
	{
		$maxSize = Configuration::getMaxSizeForMarkdownRender();
		if (strlen($contentBase64) > 4 * (int)ceil($maxSize / 3))
		{
			return $this->refuse(ReadinessService::ERROR_TOO_LARGE, $who);
		}
		$bytes = base64_decode($contentBase64, true);
		if ($bytes === false)
		{
			return $this->refuse(ReadinessService::ERROR_ENCODING_UNSUPPORTED, $who);
		}
		if (strlen($bytes) > $maxSize)
		{
			return $this->refuse(ReadinessService::ERROR_TOO_LARGE, $who);
		}
		if (!mb_check_encoding($bytes, 'UTF-8'))
		{
			return $this->refuse(ReadinessService::ERROR_ENCODING_UNSUPPORTED, $who);
		}

		if ($who->userId <= 0)
		{
			return $this->refuse(AccessResolver::ERROR_ACCESS_DENIED, $who);
		}
		$auditTransaction = $this->transaction ?? new AuditTransaction(Application::getConnection());
		if (!$auditTransaction->canStartRootTransaction())
		{
			return $this->failStage(self::STAGE_ROOT_TRANSACTION_UNAVAILABLE, $who);
		}
		$realObjectId = (int)$who->file->getRealObjectId();

		// A write the lock would refuse anyway is refused before its bytes go to the upload folder.
		$precheck = $this->sessions->checkBeforeWrite($who, $hash, $baseVersion);
		if (!$precheck->isSuccess())
		{
			return $this->refuse($this->firstCode($precheck), $who);
		}

		$prepared = $this->stager->prepare($bytes, $who->file);
		if (!$prepared->isSuccess())
		{
			$error = $prepared->getErrors()[0] ?? null;

			return $this->failStage(
				$error !== null ? (string)$error->getCode() : ContentStager::STAGE_UPLOAD,
				$who,
				[],
				$error?->getMessage(),
			);
		}
		[
			'temporaryFile' => $temporaryFile,
			'stagedFileId' => $stagedFileId,
			'stagedFileArray' => $stagedFileArray,
		] = $prepared->getData();

		$cleanupDelegated = false;
		$written = null;
		try
		{
			$transactionResult = $auditTransaction->executeRoot(
				function (AuditTransaction $transaction) use (
					$who,
					$hash,
					$baseVersion,
					$realObjectId,
					$stagedFileId,
					$stagedFileArray,
					&$cleanupDelegated,
					&$written,
				): AuditTransactionOutcome {
					$transaction->addCompensation(static function () use ($stagedFileId): void {
						\CFile::delete($stagedFileId);
					});
					$cleanupDelegated = true;

					$written = $this->writeUnderLock(
						$who,
						$hash,
						$baseVersion,
						$realObjectId,
						$stagedFileArray,
						$transaction,
					);

					return $written->isSuccess()
						? AuditTransactionOutcome::success($written)
						: AuditTransactionOutcome::failure($written)
					;
				},
			);

			// A failed write of the file rolls back with the outcome of its own, which carries no reason.
			$result = $transactionResult->isSuccess()
				? $transactionResult->getOutcome()->getValue()
				: ($written instanceof Result && !$written->isSuccess() ? $written : null)
			;
			$isSettled = $transactionResult->isSuccess() || $transactionResult->isRollbackConfirmed();
			if ($result instanceof Result && $isSettled)
			{
				foreach ($transactionResult->getExceptions() as $exception)
				{
					Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				}

				return $result;
			}

			$exception = $transactionResult->getExceptions()[0] ?? null;
			if ($exception !== null)
			{
				throw $exception;
			}

			// A step that failed under the lock has already put its own stage into the journal.
			if ($result instanceof Result && $this->firstCode($result) === ReadinessService::ERROR_WRITE_FAILED)
			{
				return $this->refuse(ReadinessService::ERROR_WRITE_FAILED, $who);
			}

			return $this->failStage(self::STAGE_TRANSACTION_FAILED, $who);
		}
		finally
		{
			if ($stagedFileId > 0 && !$cleanupDelegated)
			{
				\CFile::delete($stagedFileId);
			}
			if (is_string($temporaryFile) && is_file($temporaryFile))
			{
				unlink($temporaryFile);
			}
		}
	}

	private function writeUnderLock(
		EditorIdentity $who,
		string $hash,
		int $baseVersion,
		int $realObjectId,
		array $stagedFileArray,
		AuditTransaction $transaction,
	): Result
	{
		$this->lockObject($realObjectId);
		$lockedFile = ($this->fileLoader)($realObjectId, ['STORAGE']);
		if (!$lockedFile instanceof File || $lockedFile->isDeleted())
		{
			return $this->refuse(AccessResolver::ERROR_ACCESS_DENIED, $who);
		}

		$access = $this->accessResolver->resolve($lockedFile, $who->userId, $who->uniqueCode, $who->externalLink);
		if (!$access->isSuccess())
		{
			$code = $this->firstCode($access);

			return $this->refuse(
				in_array($code, self::KNOWN_REFUSAL_CODES, true) ? $code : AccessResolver::ERROR_ACCESS_DENIED,
				$who,
			);
		}
		/** @var EditorIdentity $lockedWho */
		$lockedWho = $access->getData()['identity'];

		$touch = $this->sessions->retakeOrTouch($lockedWho, $hash, $baseVersion, 0);
		if (!$touch->isSuccess())
		{
			return $this->describeTouchRefusal($touch, $lockedWho);
		}
		/** @var DocumentSession $session */
		$session = $touch->getData()['session'];
		$sessionBase = $session->getContext()?->getMarkdownEditorState()['baseVersion'] ?? null;
		if ($sessionBase !== (int)$lockedFile->getGlobalContentVersion())
		{
			return $this->refuse(SessionService::ERROR_CONTENT_CHANGED, $who);
		}

		$version = $lockedFile->addVersion(
			$stagedFileArray,
			$who->userId,
			false,
			[
				'commentAttachedObjects' => false,
				'editorSessionAudit' => [
					'editor' => 'markdown',
					'session' => (string)$session->getId(),
					'authorId' => $lockedWho->userId,
				],
			],
			$transaction,
		);
		if (!$version instanceof Version)
		{
			return $this->describeWriteError($lockedFile, $who);
		}

		// A refusal from here on rolls back the version written: the transaction fails with it.
		$writtenFile = ($this->fileLoader)($realObjectId, []);
		if (!$writtenFile instanceof File)
		{
			return $this->failStage(self::STAGE_RELOAD_WRITTEN_FILE, $who);
		}
		$rebase = $this->sessions->rebase($session, (int)$writtenFile->getGlobalContentVersion());
		if (!$rebase->isSuccess())
		{
			return $this->describeRebaseRefusal($rebase, $who);
		}

		return (new Result())->setData([
			'state' => $rebase->getData()['state'],
			'revision' => $this->describeRevision($writtenFile, $version),
		]);
	}

	/**
	 * The addresses of the revision the write made or joined into, signed as on the page: a join rewrites the
	 * revision under the same id, so the page has to take them from here rather than from what it was built with.
	 *
	 * @return array{id: int, contentUrl: string, downloadUrl: string}
	 */
	private function describeRevision(File $file, Version $version): array
	{
		$urlManager = Driver::getInstance()->getUrlManager();
		$versionId = (int)$version->getId();
		$signature = (new UnifiedLinkSignature())->getUlsForVersion((int)$file->getId(), $versionId);

		return [
			'id' => $versionId,
			'contentUrl' => $this->sign($urlManager->getUrlForShowMarkdownVersion($versionId), $signature),
			'downloadUrl' => $this->sign((string)$urlManager->getUrlForDownloadVersion($version), $signature),
		];
	}

	/**
	 * An own session taken over by somebody else while it was out is, for the one who writes, a file changed
	 * under them: one message (AC-033), the code still telling the lock is held.
	 */
	private function describeTouchRefusal(Result $touch, EditorIdentity $who): Result
	{
		$codes = $this->errorCodes($touch->getErrors());
		$code = $codes[0] ?? null;
		if ($code === null)
		{
			return $this->failStage(self::STAGE_TOUCH_EMPTY, $who);
		}
		if ($code === SessionService::ERROR_TOUCH_FILE_NOT_LOADED)
		{
			return $this->failStage(self::STAGE_TOUCH_FILE_NOT_LOADED, $who);
		}
		if (!in_array($code, self::KNOWN_REFUSAL_CODES, true))
		{
			return $this->failStage(self::STAGE_TOUCH_UNKNOWN_CODE, $who, $codes);
		}
		if ($code !== SessionService::ERROR_SESSION_BUSY)
		{
			return $this->refuse($code, $who);
		}

		$busy = $this->readiness->describeRefusal(
			$code,
			$this->sessions->findBlockingSession((int)$who->file->getRealObjectId()),
			$who->userId,
			$who->isGuest(),
		);
		$changed = $this->readiness->describeRefusal(SessionService::ERROR_CONTENT_CHANGED, null, $who->userId);

		return (new Result())->addError(new Error($changed->getMessage(), $code, $busy->getCustomData()));
	}

	private function describeWriteError(File $file, EditorIdentity $who): Result
	{
		$restrictionCodes = [
			File::ERROR_FORMAT_RESTRICTED => ReadinessService::ERROR_FORMAT_RESTRICTED,
			File::ERROR_PERSONAL_QUOTA_EXCEEDED => ReadinessService::ERROR_PERSONAL_QUOTA_EXCEEDED,
		];
		foreach ($restrictionCodes as $fileCode => $code)
		{
			$error = $file->getErrorByCode($fileCode);
			if ($error !== null)
			{
				// The file names the reason of its own refusal best, with the figures of the quota.
				$message = (string)$error->getMessage();

				return $message !== ''
					? (new Result())->addError(new Error($message, $code, $error->getCustomData()))
					: $this->refuse($code, $who)
				;
			}
		}
		if ($file->getErrorByCode(File::ERROR_EXCLUSIVE_LOCK))
		{
			return $this->refuse(ReadinessService::ERROR_FILE_LOCKED, $who);
		}

		// The texts of the errors of File may carry names and values: only their codes go to the journal.
		return $this->failStage(self::STAGE_ADD_VERSION, $who, $this->errorCodes($file->getErrors()));
	}

	/**
	 * The texts of the errors of the ORM may carry names and values: neither the answer nor the journal gets them.
	 */
	private function describeRebaseRefusal(Result $rebase, EditorIdentity $who): Result
	{
		$codes = $this->errorCodes($rebase->getErrors());
		$code = $codes[0] ?? null;
		if ($code === null)
		{
			return $this->failStage(self::STAGE_REBASE_EMPTY, $who);
		}
		if ($code === SessionService::ERROR_REBASE_NO_CONTEXT)
		{
			return $this->failStage(self::STAGE_REBASE_NO_CONTEXT, $who);
		}
		if (!in_array($code, self::KNOWN_REFUSAL_CODES, true))
		{
			return $this->failStage(self::STAGE_REBASE_UNKNOWN_CODE, $who, $codes);
		}

		return $this->refuse($code, $who);
	}

	/**
	 * @param Error[] $errors
	 * @return string[]
	 */
	private function errorCodes(array $errors): array
	{
		return array_map(static fn(Error $error): string => (string)$error->getCode(), array_values($errors));
	}

	private function firstCode(Result $result): string
	{
		$error = $result->getErrors()[0] ?? null;

		return $error !== null ? (string)$error->getCode() : AccessResolver::ERROR_ACCESS_DENIED;
	}

	private function lockObject(int $objectId): void
	{
		$table = ObjectTable::getTableName();
		Application::getConnection()->queryExecute("SELECT ID FROM {$table} WHERE ID = {$objectId} FOR UPDATE");
	}

	private function sign(string $url, string $signature): string
	{
		return (string)(new Uri($url))->addParams(['_uls' => $signature]);
	}

	/**
	 * A technical failure of the stage: its record goes to the journal, the editor gets write_failed.
	 *
	 * @param string[] $codes
	 */
	private function failStage(string $stage, EditorIdentity $who, array $codes = [], ?string $text = null): Result
	{
		$this->logger->log(
			$stage,
			(int)$who->file->getRealObjectId(),
			$codes,
			$text,
			(string)$who->file->getName(),
		);

		return $this->refuse(ReadinessService::ERROR_WRITE_FAILED, $who);
	}

	private function refuse(string $code, EditorIdentity $who): Result
	{
		return (new Result())->addError($this->readiness->describeRefusal($code, null, $who->userId));
	}
}
