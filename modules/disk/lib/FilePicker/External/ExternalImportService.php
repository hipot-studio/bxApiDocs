<?php

declare(strict_types=1);

namespace Bitrix\Disk\FilePicker\External;

use Bitrix\Disk\Document\CloudImport\Entry;
use Bitrix\Disk\Document\CloudImport\ImportManager;
use Bitrix\Disk\Document\DocumentHandler;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\FilePicker\FileTypeClassifier;
use Bitrix\Disk\FilePicker\SignedConfig;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Integration\Bitrix24Manager;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Internals\CloudImportTable;
use Bitrix\Disk\Internals\Error\ErrorCollection;
use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

final class ExternalImportService
{
	private const PREFETCH_START_WAIT_SECONDS = 3;
	private const GOOGLE_EXPORT_MIME_TYPES = [
		'application/vnd.google-apps.document',
		'application/vnd.google-apps.spreadsheet',
		'application/vnd.google-apps.presentation',
	];

	private readonly ExternalSourceProvider $sources;
	private readonly ExternalImportSessionStore $session;
	private readonly \Closure $isImportFeatureEnabled;

	public function __construct(private readonly int $userId, ?\Closure $isImportFeatureEnabled = null)
	{
		$this->isImportFeatureEnabled = $isImportFeatureEnabled
			?? static fn (): bool => (bool)Bitrix24Manager::isFeatureEnabled('disk_import_cloud_files')
		;
		$this->sources = new ExternalSourceProvider($userId, isImportFeatureEnabled: $this->isImportFeatureEnabled);
		$this->session = new ExternalImportSessionStore($userId);
	}

	public function start(
		string $provider,
		string $connectionId,
		string $externalId,
		bool $downloadFirstChunk = false,
		?string $retryToken = null,
	): Result
	{
		$prepared = $this->runOperation(
			$provider,
			'import_start_failed',
			fn (): Result => $this->prepareImport($provider, $connectionId, $externalId, $retryToken),
			lockConnection: false,
		);
		if (!$prepared->isSuccess())
		{
			return $prepared;
		}

		$started = $this->runOperation(
			$provider,
			'import_start_failed',
			fn (): Result => $this->runForConnectedHandler(
				$provider,
				$connectionId,
				'import_start_failed',
				fn (): Result => $this->saveNewImport($prepared->getData(), $provider, $connectionId),
				lockForWrite: true,
			),
			connectionWaitSeconds: $downloadFirstChunk
				? self::PREFETCH_START_WAIT_SECONDS
				: ExternalConnectionLock::DEFAULT_WAIT_SECONDS,
		);

		if (!$started->isSuccess())
		{
			return $this->retryWithPreparation($started, $provider, $connectionId, $externalId, $prepared->getData());
		}

		$entry = $started->getData()['entry'];
		$progress = $this->getProgress($entry);
		if (
			$downloadFirstChunk
			&& $progress['contentSize'] > 0
			&& $progress['contentSize'] <= ImportManager::CHUNK_SIZE
			&& !in_array($entry->getMimeType(), self::GOOGLE_EXPORT_MIME_TYPES, true)
		)
		{
			$chunk = $this->uploadChunk($provider, $connectionId, $progress['importId']);
			$progress = $chunk->isSuccess()
				? array_intersect_key($chunk->getData(), $progress)
				: $progress + ['firstChunkError' => $chunk->getErrors()[0]->getCode()]
			;
		}

		return $started->setData($progress);
	}

	private function prepareImport(string $provider, string $connectionId, string $externalId, ?string $retryToken): Result
	{
		if (!ExternalBrowser::isValidId($provider, $externalId))
		{
			return ExternalSourceProvider::error('import_start_failed');
		}

		if ($retryToken !== null)
		{
			$fields = $this->session->takePreparation($retryToken, $provider, $connectionId, $externalId);

			return $fields === null
				? ExternalSourceProvider::error('import_start_failed')
				: (new Result())->setData($fields)
			;
		}

		return $this->runForConnectedHandler(
			$provider,
			$connectionId,
			'import_start_failed',
			function (DocumentHandler $handler, callable $authorize) use ($externalId): Result {
				if (!$authorize())
				{
					return ExternalSourceProvider::error('authorization_required');
				}

				$fields = (new ImportManager($handler))->preparePickerImport($externalId);

				return $fields !== null
					? (new Result())->setData($fields)
					: $this->requestError($handler, 'import_start_failed')
				;
			},
		);
	}

	private function saveNewImport(array $fields, string $provider, string $connectionId): Result
	{
		$completed = $this->findCompletedImport($fields, $provider, $connectionId);
		if ($completed !== null)
		{
			return (new Result())->setData(['entry' => $completed]);
		}

		$entry = Entry::add($fields, new ErrorCollection());
		if (!$entry instanceof Entry)
		{
			return ExternalSourceProvider::error('import_start_failed');
		}

		try
		{
			$this->saveBinding(
				(int)$entry->getId(), $provider, $connectionId,
				externalId: (string)$fields['SERVICE_OBJECT_ID'], etag: (string)($fields['ETAG'] ?? ''),
			);
		}
		catch (\Throwable $exception)
		{
			CloudImportTable::delete($entry->getId());
			throw $exception;
		}

		return (new Result())->setData(['entry' => $entry]);
	}

	private function findCompletedImport(array $fields, string $provider, string $connectionId): ?Entry
	{
		if (empty($fields['ETAG']))
		{
			return null;
		}

		$this->session->open();
		try
		{
			$imports = $this->session->getCompletedImports(
				$provider, $connectionId, (string)$fields['SERVICE_OBJECT_ID'], (string)$fields['ETAG'],
			);
		}
		finally
		{
			$this->session->release();
		}

		if ($imports === [])
		{
			return null;
		}

		$rows = CloudImportTable::query()
			->setSelect(['ID', 'OBJECT_ID', 'SERVICE_OBJECT_ID', 'ETAG'])
			->whereIn('ID', array_keys($imports))
			->where('USER_ID', $this->userId)
			->where('SERVICE', $provider)
			->where('SERVICE_OBJECT_ID', $fields['SERVICE_OBJECT_ID'])
			->where('ETAG', $fields['ETAG'])
			->where('CONTENT_SIZE', $fields['CONTENT_SIZE'])
			->where('MIME_TYPE', $fields['MIME_TYPE'])
			->where('CONTENT_URL', Entry::PICKER_IMPORT_ORIGIN)
			->setOrder(['ID' => 'DESC'])
			->exec()
		;
		while ($row = $rows->fetch())
		{
			if ($row['SERVICE_OBJECT_ID'] !== (string)$fields['SERVICE_OBJECT_ID']
				|| $row['ETAG'] !== (string)$fields['ETAG'])
			{
				continue;
			}

			$file = File::loadById((int)$row['OBJECT_ID']);
			if ($file instanceof File && !$file->isDeleted()
				&& (int)$file->getFileId() === $imports[(int)$row['ID']]
				&& $file->canRead($file->getStorage()->getSecurityContext($this->userId)))
			{
				return $this->loadEntry((int)$row['ID'], $provider);
			}
		}

		return null;
	}

	public function uploadChunk(string $provider, string $connectionId, int $importId): Result
	{
		return $this->runForImport(
			$provider,
			$connectionId,
			$importId,
			'import_chunk_failed',
			function (Entry $entry, DocumentHandler $handler, callable $authorize) use (
				$provider,
				$connectionId,
				$importId,
			): Result {
				$result = $this->uploadEntryChunk($entry, $handler, $authorize);
				if (!$result->isSuccess())
				{
					return $result;
				}

				return $this->commitImportStep(
					$provider,
					$connectionId,
					$importId,
					'import_chunk_failed',
					static fn (): Result => $result,
				);
			},
		);
	}

	private function uploadEntryChunk(Entry $entry, DocumentHandler $handler, callable $authorize): Result
	{
		if ($this->isComplete($entry))
		{
			return (new Result())->setData($this->getProgress($entry) + ['complete' => true]);
		}

		if (!$authorize())
		{
			return ExternalSourceProvider::error('authorization_required');
		}

		if ($this->isZeroByteCandidate($entry))
		{
			$metadata = (new ImportManager($handler))->readEntryMetadata($entry);

			return self::isEmptyFileMetadata($metadata)
				? (new Result())->setData($this->getProgress($entry) + ['complete' => true])
				: $this->requestError($handler, 'import_chunk_failed')
			;
		}

		if (!(new ImportManager($handler))->uploadChunk($entry))
		{
			return $this->requestError($handler, 'import_chunk_failed');
		}

		return (new Result())->setData($this->getProgress($entry) + ['complete' => $this->isComplete($entry)]);
	}

	public function finish(
		string $provider,
		string $connectionId,
		int $importId,
		?SignedConfig $signedConfig,
		?string $retryToken = null,
	): Result
	{
		return $this->runForImport(
			$provider,
			$connectionId,
			$importId,
			'import_finish_failed',
			function (Entry $entry, DocumentHandler $handler, callable $authorize) use (
				$provider,
				$connectionId,
				$importId,
				$signedConfig,
				$retryToken,
			): Result {
				$objectId = (int)$entry->getObjectId();
				if ($objectId > 0)
				{
					return $this->commitImportStep(
						$provider,
						$connectionId,
						$importId,
						'import_finish_failed',
						static fn (): Result => (new Result())->setData(['objectId' => $objectId]),
					);
				}

				if ($retryToken === null && !$authorize())
				{
					return ExternalSourceProvider::error('authorization_required');
				}

				$complete = $this->isComplete($entry);
				$zeroByteCandidate = $this->isZeroByteCandidate($entry);
				if (!$complete && !$zeroByteCandidate)
				{
					return $this->requestError($handler, 'import_finish_failed');
				}

				$metadata = $retryToken === null
					? (new ImportManager($handler))->readEntryMetadata($entry)
					: $this->session->takePreparation($retryToken, $provider, $connectionId, $importId)
				;
				$isEmptyFile = $zeroByteCandidate && self::isEmptyFileMetadata($metadata);
				if (empty($metadata['name']) || (!$complete && !$isEmptyFile))
				{
					return $this->requestError($handler, 'import_finish_failed');
				}

				return $this->saveFile(
					$entry,
					$handler,
					$provider,
					$connectionId,
					$signedConfig,
					array_intersect_key($metadata, ['name' => true, 'size' => true, 'mimeType' => true]),
					$isEmptyFile,
				);
			},
		);
	}

	public function disconnect(string $provider, string $connectionId): Result
	{
		if (!($this->isImportFeatureEnabled)())
		{
			return ExternalSourceProvider::error('feature_disabled');
		}

		$gateway = $this->sources->getGateway();
		$serviceId = $gateway->getServiceId($provider);
		if ($serviceId === null || !$gateway->isAvailable())
		{
			return ExternalSourceProvider::error('connection_not_found');
		}

		return $this->runOperation($provider, 'disconnect_failed', function () use (
			$gateway,
			$provider,
			$serviceId,
			$connectionId,
		): Result {
			$result = $gateway->disconnect($serviceId, $connectionId);
			if (!$result['success'])
			{
				return ExternalSourceProvider::error(match ($result['errorCode'])
				{
					'USER_NOT_AUTHORIZED', 'DISCONNECT_FORBIDDEN' => 'access_denied',
					'CONNECTION_NOT_FOUND', 'INVALID_CONNECTION_ID', 'INVALID_PROVIDER' => 'connection_not_found',
					'PROVIDER_MISMATCH' => 'connection_mismatch',
					'CONNECTION_AMBIGUOUS' => 'ambiguous_connection',
					'OPERATION_IN_PROGRESS' => 'operation_in_progress',
					default => 'disconnect_failed',
				});
			}

			$this->session->open();
			try
			{
				$this->session->removeConnection($provider, $connectionId);
			}
			finally
			{
				$this->session->release();
			}

			return (new Result())->setData(['provider' => $provider, 'disconnected' => true]);
		}, lockConnection: false);
	}

	private function runOperation(
		string $provider,
		string $errorCode,
		\Closure $operation,
		?int $importId = null,
		bool $lockConnection = true,
		int $connectionWaitSeconds = ExternalConnectionLock::DEFAULT_WAIT_SECONDS,
	): Result
	{
		$serviceId = $this->sources->getGateway()->getServiceId($provider);
		if ($serviceId === null)
		{
			return ExternalSourceProvider::error('connection_mismatch');
		}

		try
		{
			$this->session->release();
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$importLock = $importId === null ? null : ExternalConnectionLock::acquireImport($this->userId, $importId);
				if ($importId !== null && $importLock === null)
				{
					return ExternalSourceProvider::error('operation_in_progress');
				}

				try
				{
					$connectionLock = $lockConnection
						? ExternalConnectionLock::acquire($this->userId, $serviceId, $connectionWaitSeconds)
						: null
					;
					if ($lockConnection && $connectionLock === null)
					{
						return ExternalSourceProvider::error('operation_in_progress');
					}

					try
					{
						return $operation();
					}
					finally
					{
						$connectionLock?->release();
					}
				}
				finally
				{
					$importLock?->release();
				}
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
		catch (\Throwable)
		{
			return ExternalSourceProvider::error($errorCode);
		}
	}

	private function runForImport(
		string $provider,
		string $connectionId,
		int $importId,
		string $errorCode,
		\Closure $operation,
	): Result
	{
		return $this->runOperation($provider, $errorCode, function () use (
			$provider,
			$connectionId,
			$importId,
			$errorCode,
			$operation,
		): Result {
			$this->session->open();
			try
			{
				if (!$this->session->has($importId, $provider, $connectionId))
				{
					return ExternalSourceProvider::error('import_not_found');
				}
			}
			finally
			{
				$this->session->release();
			}

			return $this->runForConnectedHandler(
				$provider,
				$connectionId,
				$errorCode,
				function (DocumentHandler $handler, callable $authorize) use ($importId, $provider, $operation): Result {
					$entry = $this->loadEntry($importId, $provider);

					return $entry === null
						? ExternalSourceProvider::error('import_not_found')
						: $operation($entry, $handler, $authorize)
					;
				},
			);
		}, $importId, lockConnection: false);
	}

	private function commitImportStep(
		string $provider,
		string $connectionId,
		int $importId,
		string $errorCode,
		\Closure $operation,
	): Result
	{
		return $this->runOperation(
			$provider,
			$errorCode,
			fn (): Result => $this->runForConnectedHandler(
				$provider,
				$connectionId,
				$errorCode,
				function () use ($provider, $connectionId, $importId, $operation, $errorCode): Result {
					$result = $operation();
					if (!$result->isSuccess())
					{
						return $result;
					}

					$data = $result->getData();
					$fileId = isset($data['fileId']) ? (int)$data['fileId'] : null;
					unset($data['fileId']);
					$result->setData($data);
					$committed = (int)($data['objectId'] ?? 0) > 0;
					try
					{
						$binding = $this->runForConnectedHandler(
							$provider,
							$connectionId,
							$errorCode,
							function () use ($provider, $connectionId, $importId, $result, $fileId): Result {
								$this->saveBinding(
									$importId, $provider, $connectionId, $fileId,
								);

								return $result;
							},
							lockForWrite: true,
						);
					}
					catch (\Throwable $exception)
					{
						if (!$committed)
						{
							throw $exception;
						}

						return $result;
					}

					return $committed ? $result : $binding;
				},
			),
		);
	}

	private function runForConnectedHandler(
		string $provider,
		string $connectionId,
		string $errorCode,
		callable $operation,
		bool $lockForWrite = false,
	): Result
	{
		$result = $this->sources->runForConnectedHandler($provider, $connectionId, $operation, $lockForWrite);
		if ($result->isSuccess())
		{
			return $result;
		}

		return match ($result->getErrors()[0]->getCode())
		{
			'external_request_failed' => ExternalSourceProvider::error($errorCode),
			'connection_not_found' => ExternalSourceProvider::error('connection_mismatch'),
			default => $result,
		};
	}

	private function retryWithPreparation(
		Result $result,
		string $provider,
		string $connectionId,
		int|string $target,
		array $data,
	): Result
	{
		if ($result->isSuccess() || $result->getErrors()[0]->getCode() !== 'operation_in_progress')
		{
			return $result;
		}

		try
		{
			$token = $this->session->rememberPreparation($provider, $connectionId, $target, $data);
		}
		catch (\Throwable)
		{
			return $result;
		}

		return (new Result())->addError(new Error(
			'operation_in_progress',
			'operation_in_progress',
			['retryToken' => $token],
		));
	}

	private function loadEntry(int $importId, string $provider): ?Entry
	{
		$entry = Entry::load(['=ID' => $importId, '=USER_ID' => $this->userId, '=SERVICE' => $provider]);

		return $entry?->isPickerImport() === true ? $entry : null;
	}

	private function saveBinding(
		int $importId,
		string $provider,
		string $connectionId,
		?int $fileId = null,
		?string $externalId = null,
		?string $etag = null,
	): void
	{
		$this->session->open();
		try
		{
			$this->session->save($importId, $provider, $connectionId, $fileId, $externalId, $etag);
		}
		finally
		{
			$this->session->release();
		}
	}

	private function isComplete(Entry $entry): bool
	{
		return (int)$entry->getObjectId() > 0
			|| ($entry->isDownloaded() && $entry->getTmpFile() !== null)
		;
	}

	private function isZeroByteCandidate(Entry $entry): bool
	{
		return (int)$entry->getContentSize() === 0
			&& !in_array($entry->getMimeType(), self::GOOGLE_EXPORT_MIME_TYPES, true)
		;
	}

	private static function isEmptyFileMetadata(?array $metadata): bool
	{
		$size = $metadata['size'] ?? null;

		return ($size === 0 || $size === '0') && !empty($metadata['name']) && !empty($metadata['mimeType']);
	}

	private function saveFile(
		Entry $entry,
		DocumentHandler $handler,
		string $provider,
		string $connectionId,
		?SignedConfig $signedConfig,
		array $metadata,
		bool $isEmptyFile,
	): Result
	{
		$result = $this->commitImportStep(
			$provider,
			$connectionId,
			(int)$entry->getId(),
			'import_finish_failed',
			fn (): Result => $this->savePreparedFile(
				$entry, $handler, $provider, $connectionId, $signedConfig, $metadata, $isEmptyFile,
			),
		);

		return $this->retryWithPreparation($result, $provider, $connectionId, (int)$entry->getId(), $metadata);
	}

	private function savePreparedFile(
		Entry $entry,
		DocumentHandler $handler,
		string $provider,
		string $connectionId,
		?SignedConfig $signedConfig,
		array $metadata,
		bool $isEmptyFile,
	): Result
	{
		$storage = Driver::getInstance()->getStorageByUserId($this->userId);
		$folder = $storage?->getSpecificFolderByCode($handler::SPECIFIC_FOLDER_CODE);
		if (!$folder instanceof Folder || !$folder->canAdd($storage->getSecurityContext($this->userId)))
		{
			return ExternalSourceProvider::error('import_finish_failed');
		}

		$transaction = new AuditTransaction(Application::getConnection());
		if (!$transaction->canStartRootTransaction())
		{
			return ExternalSourceProvider::error('import_finish_failed');
		}

		$staged = (new ImportManager($handler))->stagePickerFile(
			$entry,
			$folder,
			$isEmptyFile ? $metadata : null,
			$metadata,
		);
		if ($staged === null)
		{
			return $this->requestError($handler, 'import_finish_failed');
		}

		$fileId = (int)$staged['FILE_ID'];
		$cleanupDelegated = false;
		unset($staged[File::FILE_OWNERSHIP_DATA_KEY]);
		$createFile = function (AuditTransaction $transaction) use (
			$entry,
			$folder,
			$staged,
			$fileId,
			$provider,
			$signedConfig,
			&$cleanupDelegated,
		): AuditTransactionOutcome {
			$transaction->addCompensation(static function () use ($fileId): void {
				\CFile::delete($fileId);
			});
			$cleanupDelegated = true;

			$file = $folder->addFile($staged, [], true, auditTransaction: $transaction);
			if (!$file instanceof File || !$this->passesSignedFilter($file, $signedConfig) || !$entry->linkObject($file))
			{
				return AuditTransactionOutcome::failure();
			}

			$objectId = (int)$file->getId();
			$linkedEntry = $this->loadEntry((int)$entry->getId(), $provider);
			if ($objectId <= 0 || (int)$linkedEntry?->getObjectId() !== $objectId)
			{
				return AuditTransactionOutcome::failure();
			}

			return AuditTransactionOutcome::success(['objectId' => $objectId, 'fileId' => (int)$file->getFileId()]);
		};
		try
		{
			$result = $transaction->executeRoot(function (AuditTransaction $transaction) use (
				$provider,
				$connectionId,
				$createFile,
			): AuditTransactionOutcome {
				$gateway = $this->sources->getGateway();
				try
				{
					return $gateway->runForLockedConnection(
						$gateway->getServiceId($provider),
						$connectionId,
						static fn (): AuditTransactionOutcome => $createFile($transaction),
					);
				}
				catch (ConnectionException)
				{
					return AuditTransactionOutcome::failure('connection_mismatch');
				}
			});
			if ($result->getOutcome()->getValue() === 'connection_mismatch')
			{
				return ExternalSourceProvider::error('connection_mismatch');
			}

			return $result->isSuccess()
				? (new Result())->setData($result->getOutcome()->getValue())
				: $this->requestError($handler, 'import_finish_failed')
				;
		}
		finally
		{
			if (!$cleanupDelegated)
			{
				\CFile::delete($fileId);
			}
		}
	}

	private function passesSignedFilter(File $file, ?SignedConfig $signedConfig): bool
	{
		$allowedTypes = $signedConfig?->getAllowedFileTypes() ?? [];
		if ($allowedTypes === [])
		{
			return true;
		}

		$type = (new FileTypeClassifier())->classifyByName($file->getName());

		return in_array($type, $allowedTypes, true);
	}

	private function getProgress(Entry $entry): array
	{
		return [
			'importId' => (int)$entry->getId(),
			'contentSize' => (int)$entry->getContentSize(),
			'downloadedContentSize' => (int)$entry->getDownloadedContentSize(),
		];
	}

	private function requestError(DocumentHandler $handler, string $errorCode): Result
	{
		return ExternalSourceProvider::error($handler->isRequiredAuthorization() ? 'authorization_required' : $errorCode);
	}
}
