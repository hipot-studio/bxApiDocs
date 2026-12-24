<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\HtmlEditor;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Enum\WriteOperationContext;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class SaveService
{
	public function __construct(
		private readonly ?SessionService $sessionService = null,
	)
	{
	}

	public function saveHtml(
		File $file,
		int $userId,
		string $sessionHash,
		string $html,
		string $baseVersion,
		?int $attachedObjectId = null,
		?string $uniqueCode = null,
	): Result
	{
		if (preg_match('/^[0-9a-f]{12}$/D', $baseVersion) !== 1)
		{
			return $this->error('content_version_conflict');
		}
		if (strlen($html) > Configuration::getMaxSizeForHtmlViewer())
		{
			return $this->error('content_too_large');
		}

		$auditTransaction = new AuditTransaction(Application::getConnection());
		if (!$auditTransaction->canStartRootTransaction())
		{
			return $this->error('access_denied');
		}

		$sessionService = $this->sessionService ?? new SessionService();
		if ($uniqueCode !== null && !AvailabilityService::matchesUniqueCode($file, $uniqueCode))
		{
			return $this->error('access_denied');
		}
		$shouldCheckUnifiedLink = $uniqueCode !== null;
		$active = $sessionService->resolveBoundActiveSession(
			$file,
			$userId,
			$sessionHash,
			$attachedObjectId,
			$shouldCheckUnifiedLink,
		);
		if (!$active->isSuccess())
		{
			return $active;
		}

		$realObjectId = (int)$file->getRealObjectId();
		$preparedFile = File::loadById($realObjectId);
		if (!$preparedFile)
		{
			return $this->error('access_denied');
		}

		$preparedFileId = (int)$preparedFile->getFileId();
		$preparedContentVersion = (int)$preparedFile->getGlobalContentVersion();
		$stagedFileId = 0;
		$cleanupDelegated = false;
		try
		{
			$currentContent = $this->readContent($preparedFileId);
			$contentCheck = $currentContent === null
				? $this->error('content_version_conflict')
				: (new InlineImageLimit())->validate($currentContent, $html)
			;
			$stagedFileArray = null;
			if ($contentCheck->isSuccess())
			{
				$stagedFileId = $this->stageHtml($preparedFile, $html);
				$stagedFileArray = $stagedFileId > 0 ? \CFile::getFileArray($stagedFileId) : null;
				if (!$stagedFileArray)
				{
					return $this->error('access_denied');
				}
			}

			$transactionResult = $auditTransaction->executeRoot(
				function (AuditTransaction $transaction) use (
					$realObjectId,
					$userId,
					$sessionHash,
					$sessionService,
					$stagedFileId,
					$stagedFileArray,
					$contentCheck,
					$html,
					$preparedFileId,
					$preparedContentVersion,
					$attachedObjectId,
					$uniqueCode,
					$shouldCheckUnifiedLink,
					&$cleanupDelegated,
				): AuditTransactionOutcome {
					if ($stagedFileId > 0)
					{
						$transaction->addCompensation(static function () use ($stagedFileId): void {
							\CFile::delete($stagedFileId);
						});
						$cleanupDelegated = true;
					}
					$this->lockObject($realObjectId);
					$lockedFile = File::loadById($realObjectId);
					if (
						!$lockedFile
						|| ($uniqueCode !== null && !AvailabilityService::matchesUniqueCode($lockedFile, $uniqueCode))
					)
					{
						return AuditTransactionOutcome::failure($this->error('access_denied'));
					}
					try
					{
						$aiLock = (new AiLockService())->getSnapshot($realObjectId);
					}
					catch (\Throwable $exception)
					{
						Application::getInstance()->getExceptionHandler()->writeToLog($exception);

						return AuditTransactionOutcome::failure($this->error(AiLockService::ERROR_UNAVAILABLE));
					}
					if ($aiLock !== null)
					{
						return AuditTransactionOutcome::failure($this->error(AiLockService::ERROR_LOCKED));
					}
					$lockedSecurityContext = (new AvailabilityService())->getFreshSecurityContext(
						$lockedFile,
						$userId,
						$shouldCheckUnifiedLink,
					);
					if (!$lockedSecurityContext)
					{
						return AuditTransactionOutcome::failure($this->error('access_denied'));
					}
					$active = $sessionService->resolveActive(
						$lockedFile,
						$lockedSecurityContext,
						$sessionHash,
						$attachedObjectId,
						$shouldCheckUnifiedLink,
						$transaction,
					);
					if (!$active->isSuccess())
					{
						return AuditTransactionOutcome::failure($active);
					}
					/** @var DocumentSession $session */
					$session = $active->getData()['session'];

					if (
						(int)$lockedFile->getFileId() !== $preparedFileId
						|| (int)$lockedFile->getGlobalContentVersion() !== $preparedContentVersion
					)
					{
						return AuditTransactionOutcome::failure($this->error('content_version_conflict'));
					}
					if (!$contentCheck->isSuccess())
					{
						// Content validation can reveal details about the current version.
						return AuditTransactionOutcome::failure($contentCheck);
					}

					$version = $lockedFile->addVersion(
						$stagedFileArray,
						$userId,
						false,
						[
							'commentAttachedObjects' => false,
							'editorSessionAudit' => [
								'editor' => 'html',
								'session' => (string)$session->getId(),
								'authorId' => $userId,
							],
							WriteOperationContext::OPTION_KEY => WriteOperationContext::EditingSession,
							WriteOperationContext::OPTION_KEY_EDITING_SESSION_STARTED_AT =>
								$session->getCreateTime()->getTimestamp(),
						],
						$transaction,
					);
					if (!$version)
					{
						return AuditTransactionOutcome::failure($this->mapWriteError($lockedFile));
					}

					$touch = $sessionService->touchAfterSave(
						(int)$session->getId(),
						(int)$lockedFile->getGlobalContentVersion(),
					);
					if (!$touch->isSuccess())
					{
						return AuditTransactionOutcome::failure($touch);
					}

					return AuditTransactionOutcome::success((new Result())->setData([
						'ok' => true,
						'version' => substr(sha1($html), 0, 12),
						'contentBase64' => base64_encode($html),
						'state' => $touch->getData()['state'],
					]));
				},
			);

			$result = $transactionResult->getOutcome()->getValue();
			if ($result instanceof Result && ($transactionResult->isSuccess() || $transactionResult->isRollbackConfirmed()))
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

			return $this->error('access_denied');
		}
		finally
		{
			if ($stagedFileId > 0 && !$cleanupDelegated)
			{
				\CFile::delete($stagedFileId);
			}
		}
	}

	private function stageHtml(File $file, string $html): int
	{
		$temporaryFile = tempnam(sys_get_temp_dir(), 'disk-html-save-');
		if ($temporaryFile === false)
		{
			return 0;
		}

		try
		{
			if (file_put_contents($temporaryFile, $html) === false)
			{
				return 0;
			}
			$fileArray = \CFile::makeFileArray($temporaryFile);
			$fileArray['name'] = $file->getName();
			$fileArray['type'] = 'text/html';
			$fileArray['size'] = filesize($temporaryFile);
			$fileArray['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;

			return (int)\CFile::saveFile($fileArray, Driver::INTERNAL_MODULE_ID, true, true);
		}
		finally
		{
			if (is_file($temporaryFile))
			{
				unlink($temporaryFile);
			}
		}
	}

	private function readContent(int $fileId): ?string
	{
		$fileArray = \CFile::makeFileArray($fileId);
		if (empty($fileArray['tmp_name']) || !is_file($fileArray['tmp_name']))
		{
			return null;
		}
		$content = file_get_contents($fileArray['tmp_name']);

		return $content === false ? null : $content;
	}

	private function lockObject(int $objectId): void
	{
		$table = ObjectTable::getTableName();
		Application::getConnection()->queryExecute("SELECT ID FROM {$table} WHERE ID = {$objectId} FOR UPDATE");
	}

	private function mapWriteError(File $file): Result
	{
		foreach ([AiLockService::ERROR_LOCKED, AiLockService::ERROR_UNAVAILABLE] as $code)
		{
			if ($file->getErrorByCode($code))
			{
				return $this->error($code);
			}
		}
		if ($file->getErrorByCode(File::ERROR_EXCLUSIVE_LOCK))
		{
			return $this->error('file_locked');
		}
		if ($file->getErrorByCode(File::ERROR_FORMAT_RESTRICTED))
		{
			return $this->error('format_restricted');
		}
		if ($file->getErrorByCode(File::ERROR_PERSONAL_QUOTA_EXCEEDED))
		{
			return $this->error('personal_quota_exceeded');
		}

		return $this->error('access_denied');
	}

	private function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}
}
