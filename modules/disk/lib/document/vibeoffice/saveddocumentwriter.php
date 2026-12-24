<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\DocumentEditorUser;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformSource;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Vibeoffice\Logging\DatabaseFailureResult;
use Bitrix\Disk\Document\Vibeoffice\Logging\DiagnosticContext;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\Document\Vibeoffice\Logging\SaveFailureDiagnostic;
use Bitrix\Disk\Document\Vibeoffice\Internal\SavedSnapshotProofResolver;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\Models\SavedSnapshotTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookEventPolicy;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookScopeResolver;
use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Enum\WriteOperationContext;
use Bitrix\Disk\Internal\Service\Audit\AuditAvailabilityService;
use Bitrix\Disk\Internal\Service\Audit\AuditCaptureService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\TypeFile;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\Data\ConnectionPool;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\SystemException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\MimeType;
use Psr\Log\LoggerInterface;

final class SavedDocumentWriter implements SavedDocumentWriterInterface
{
	/** The platform no longer has the saved file of a delivery whose version is not written. */
	public const ERROR_SAVED_FILE_MISSING = 'vibeoffice_saved_file_missing';
	private const FALLBACK_SESSION_BATCH_SIZE = 100;
	private const NOTIFICATION_LOCK_CONNECTION = 'disk_vo_notification';

	private readonly WebhookScopeResolver $scopeResolver;
	private readonly SavedSnapshotProofResolver $snapshotProofResolver;

	private array $ownerCandidates = [];
	private int $ownerCandidatesExamined = 0;
	/** @var array{ledgerId: int, copyId: int, payload: array, authorId: int}|null */
	private ?array $preparedCopyAuthor = null;

	public function __construct(
		private readonly DocumentStateRepository $repository = new DocumentStateRepository(),
		private readonly ConflictCopyService $copyService = new ConflictCopyService(),
		private readonly ConflictNotifier $notifier = new ConflictNotifier(),
		private readonly ?Configuration $configuration = null,
		private readonly ?LoggerInterface $diagnosticLogger = null,
		private readonly ?\Closure $deliveryLoader = null,
		private readonly SavedSnapshotHasher $snapshotHasher = new SavedSnapshotHasher(),
		private readonly SavedVersionJoinPolicy $joinPolicy = new SavedVersionJoinPolicy(),
		private readonly bool $supportsSavedApplyAck = false,
		private readonly ?PlatformSource $source = null,
		private readonly ?SavedFileDownloader $fileDownloader = null,
	)
	{
		$this->scopeResolver = new WebhookScopeResolver($repository, new SessionRegistry($repository));
		$this->snapshotProofResolver = new SavedSnapshotProofResolver($this->snapshotHasher);
	}

	public function prepare(int $ledgerId, array $payload): Result
	{
		$this->preparedCopyAuthor = null;
		$delivery = $this->getDelivery($ledgerId);
		if (!$this->matchesDelivery($delivery, $payload))
		{
			return $this->failure('Invalid saved delivery.', 'validation', $delivery, 'validation', 'validation_failed');
		}
		if ($delivery['STATUS'] === DeliveryTable::STATUS_DONE
			&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_IGNORED
			&& ($delivery['REASON'] ?? null) !== 'foreign_scope')
		{
			return (new Result())->setData(['stagedFile' => []]);
		}
		$state = $this->repository->getByKey($delivery['HOST_DOC_KEY']);
		$recoveryRecord = $state ? SaveRecoveryReference::readCopyRecord($state) : null;
		if (!$state || ((int)($state['EDIT_FENCE_STATE'] ?? 0) === 2 && $recoveryRecord === null))
		{
			return $this->failure('The saved document state is unavailable.', delivery: $delivery, reason: 'state_missing');
		}
		if ($this->repository->isDeliveryCoveredBySaveRecoveryCopy($state, $delivery, $recoveryRecord))
		{
			return $this->failure(
				'The saved delivery is covered by the recovery copy.',
				'vibeoffice_save_recovery_mismatch', $delivery, 'stage_file', 'scope_unwritable',
			);
		}
		if ($this->isApplied($delivery) || $this->getPreviousSnapshot($state, $delivery))
		{
			return (new Result())->setData(['stagedFile' => []]);
		}
		if ($recoveryRecord === null && $this->isStaleSnapshot($state, $delivery) && (
			!WebhookEventPolicy::isNonFinalForgotten($payload)
			|| !$this->getForgottenRecovery(
				$state, $payload, $this->classifyPlacement($delivery, $payload), (int)$state['OBJECT_ID'],
			)['copy']
		))
		{
			return (new Result())->setData(['stagedFile' => []]);
		}
		$this->prepareConflictCopyAuthor($state, $delivery, $payload);
		if ((int)$delivery['STAGED_FILE_ID'] > 0)
		{
			$staged = \CFile::GetFileArray((int)$delivery['STAGED_FILE_ID']);
			if ($staged)
			{
				return (new Result())->setData(['stagedFile' => $staged]);
			}
		}
		$file = File::loadById((int)$state['OBJECT_ID']);
		if (!$file)
		{
			return $this->failure('The saved document is unavailable.', delivery: $delivery, reason: 'file_missing')
				->setData(['originalFileMissing' => true])
			;
		}
		$url = (string)($payload['file_url'] ?? '');
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->failure(
				'Saved download requires an unlocked caller.', 'vibeoffice_download_locked', $delivery,
			);
		}
		if (!($this->source ?? PlatformSource::current(
			$this->getConfiguration()->getServer(), (string)$this->getConfiguration()->getWebhookSecret(),
		))->allowsFileUrl($url))
		{
			return $this->failure(
				'The saved document URL is not allowed.', 'ssrf_blocked', $delivery, 'download', 'url_rejected',
			);
		}
		$downloader = ($this->fileDownloader ?? null) ?? new SavedFileDownloader();
		$download = $downloader->download($url);
		if (!$download->isSuccess())
		{
			// The version of this delivery is not written: it is checked above, before the download.
			$missing = $this->supportsSavedApplyAck && SavedFileDownloader::isMissingFile($download);

			return $this->failure(
				'Could not download the saved document.',
				$missing ? self::ERROR_SAVED_FILE_MISSING : 'download_failed',
				$delivery, 'download', 'download_failed',
				static fn(): array => SavedFileDownloader::failureDiagnostic($download),
			);
		}
		$tmp = (string)$download->getData()['file'];
		try
		{
			$array = \CFile::MakeFileArray($tmp);
			if (!is_array($array) || empty($array['tmp_name']))
			{
				return $this->failure(
					'The saved document is not readable.', 'download_failed', $delivery,
					'download', 'downloaded_file_unreadable',
				);
			}
			$maxSize = $this->getConfiguration()->getMaxFileSize();
			if ($maxSize > 0 && (int)$array['size'] > $maxSize)
			{
				return $this->failure(
					'The saved document exceeds the file size limit.', 'vibeoffice_file_too_large', $delivery,
					'download', 'file_too_large',
				);
			}
			$documentName = $file->getName();
			$extension = $file->getExtension();
			$stagingName = 'vibeoffice-saved';
			if ($extension !== '' && strlen($extension) <= 255 - strlen($stagingName) - 1)
			{
				$stagingName .= '.' . $extension;
			}
			$array['name'] = strlen($documentName) > 255 ? $stagingName : $documentName;
			$array['MODULE_ID'] = Driver::INTERNAL_MODULE_ID;
			if (in_array($array['type'] ?? null, ['application/encrypted', 'application/zip'], true))
			{
				$array['type'] = MimeType::getByFileExtension($file->getExtension());
			}
			$array['type'] = TypeFile::normalizeMimeType($array['type'], $documentName);
			$fileId = (int)\CFile::SaveFile($array, Driver::INTERNAL_MODULE_ID, true, true);
			$staged = $fileId > 0 ? \CFile::GetFileArray($fileId) : false;
			if (!$staged)
			{
				if ($fileId > 0)
				{
					\CFile::Delete($fileId);
				}
				return $this->failure(
					'Could not stage the saved document.', delivery: $delivery,
					stage: 'stage_file', reason: 'stage_file_failed',
				);
			}
			$alreadyDone = false;
			try
			{
				$update = $this->repository->withPrimaryTransaction(static function () use ($ledgerId, $fileId, &$alreadyDone): Result {
					$query = DeliveryTable::query()
						->setSelect(['ID', 'STATUS', 'OUTCOME', 'REASON'])
						->where('ID', $ledgerId)
						->setLimit(1);
					$current = DocumentStateRepository::fetchForUpdate($query);
					if (!$current)
					{
						return (new Result())->addError(new Error('Saved delivery row is missing.', 'vibeoffice_delivery_missing'));
					}
					$isHistoricalForeignScopeReplay = $current['STATUS'] === DeliveryTable::STATUS_DONE
						&& ($current['OUTCOME'] ?? null) === DeliveryTable::OUTCOME_IGNORED
						&& ($current['REASON'] ?? null) === 'foreign_scope';
					if (!$isHistoricalForeignScopeReplay
						&& in_array($current['STATUS'], [DeliveryTable::STATUS_DONE, DeliveryTable::STATUS_APPLIED], true))
					{
						$alreadyDone = true;

						return new Result();
					}

					return DeliveryTable::update($ledgerId, [
						'STAGED_FILE_ID' => $fileId, 'STATUS' => DeliveryTable::STATUS_STAGED,
					]);
				});
				if ($update instanceof DatabaseFailureResult)
				{
					\CFile::Delete($fileId);

					return $update->atStage('ledger');
				}
				if (!$update->isSuccess())
				{
					\CFile::Delete($fileId);

					$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

					return (new Result())->addErrors($update->getErrors());
				}
			}
			catch (\Throwable $exception)
			{
				\CFile::Delete($fileId);
				$failure = $this->getLedgerExceptionResult($exception);
				if ($failure !== null)
				{
					return $failure;
				}
				$this->logFailure($delivery, 'ledger', 'unknown_failure', exception: $exception);

				throw $exception;
			}
			if ($alreadyDone)
			{
				\CFile::Delete($fileId);

				return (new Result())->setData(['stagedFile' => []]);
			}

			return (new Result())->setData(['stagedFile' => $staged]);
		}
		finally
		{
			if (is_file($tmp))
			{
				unlink($tmp);
			}
		}
	}

	public function apply(int $ledgerId, array $payload, array $stagedFile): Result
	{
		$preparedCopyAuthor = $this->preparedCopyAuthor;
		$this->preparedCopyAuthor = null;
		if ($preparedCopyAuthor !== null && (
			$preparedCopyAuthor['ledgerId'] !== $ledgerId || $preparedCopyAuthor['payload'] !== $payload
		))
		{
			$preparedCopyAuthor = null;
		}
		$delivery = $this->getDelivery($ledgerId);
		if (!$this->matchesDelivery($delivery, $payload))
		{
			return $this->failure('Invalid saved delivery.', 'validation', $delivery, 'validation', 'validation_failed');
		}
		if ($delivery['STATUS'] === DeliveryTable::STATUS_DONE
			&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_IGNORED
			&& ($delivery['REASON'] ?? null) !== 'foreign_scope')
		{
			return new Result();
		}
		$key = $delivery['HOST_DOC_KEY'];
		if (DocumentStateRepository::isDocumentLocked($key))
		{
			return $this->failure(
				'The saved writer requires the object lock first.', 'vibeoffice_lock_order', $delivery,
				'write_version', 'scope_unwritable',
			);
		}

		$hashedFileId = (int)($stagedFile['ID'] ?? 0);
		$hash = $hashedFileId > 0 && $hashedFileId === (int)$delivery['STAGED_FILE_ID']
			? $this->snapshotHasher->hash($hashedFileId) : null;
		$canRecordRefusal = $this->supportsSavedApplyAck
			&& ($payload['source'] ?? null) === 'save'
			&& !DocumentStateRepository::hasOpenTransaction();

		$writingLedger = false;
		$result = $this->repository->withLockedDocument($key, function (array $state, ?File $file) use (
			$ledgerId, $payload, $stagedFile, $hashedFileId, $hash, $canRecordRefusal, $preparedCopyAuthor, &$writingLedger,
		): Result {
			$delivery = $this->getDelivery($ledgerId, true);
			if ($delivery && $delivery['STATUS'] === DeliveryTable::STATUS_DONE
				&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_IGNORED
				&& ($delivery['REASON'] ?? null) !== 'foreign_scope')
			{
				return new Result();
			}
			$replayingRetainedSave = array_key_exists('save_recovery_id', $payload)
				|| ($delivery['REASON'] ?? null) === DeliveryTable::REASON_SAVE_RECOVERY;
			if ($replayingRetainedSave && !(new SaveRecovery($this->repository))->matchesPermit($state, $delivery, $payload))
			{
				return $this->failure(
					'The saved recovery authorization changed before writing the document.',
					'vibeoffice_save_recovery_mismatch', $delivery, 'write_version', 'scope_unwritable',
				);
			}
			$source = $payload['source'] ?? null;
			$recoveryRecord = SaveRecoveryReference::readCopyRecord($state);
			if ($delivery && $this->repository->isDeliveryCoveredBySaveRecoveryCopy($state, $delivery, $recoveryRecord))
			{
				return $this->failure(
					'The saved delivery is covered by the recovery copy.',
					'vibeoffice_save_recovery_mismatch', $delivery, 'write_version', 'scope_unwritable',
				);
			}
			if (
				$canRecordRefusal
				&& ($payload['accept_saved_trash_defer_v1'] ?? false) === true
				&& $file?->isDeleted()
				&& $this->matchesDelivery($delivery, $payload)
				&& $this->canDeferTrashSave($state, $file, $delivery, $payload, $hashedFileId, $hash)
			)
			{
				$firstTrashDeferral = !in_array($delivery['REASON'], DeliveryTable::DEFERRED_TRASH_SAVE_REASONS, true);
				if ($delivery['REASON'] !== DeliveryTable::REASON_FILE_IN_TRASH)
				{
					$writingLedger = true;
					$deferred = DeliveryTable::update($ledgerId, ['REASON' => DeliveryTable::REASON_FILE_IN_TRASH]);
					if (!$deferred->isSuccess())
					{
						return (new Result())->addErrors($deferred->getErrors());
					}
				}

				return (new Result())->setData([
					'trashSave' => [
						'deliveryId' => (int)$delivery['DELIVERY_ID'],
						'snapshotSeq' => (int)$delivery['SNAPSHOT_SEQ'],
						'deferredRecorded' => true,
					],
					'firstTrashDeferral' => $firstTrashDeferral,
				]);
			}

			if ($canRecordRefusal && (int)$state['SESSION_TYPE'] === DocumentSession::TYPE_VIEW && $hash?->isSuccess()
				&& $this->matchesDelivery($delivery, $payload) && (int)$delivery['STAGED_FILE_ID'] === $hashedFileId
				&& $file && (int)$file->getType() === ObjectTable::TYPE_FILE && !$file->isDeleted()
				&& $this->canRefuseReadOnlySnapshot($state, $delivery, $payload))
			{
				$writingLedger = true;
				return DeliveryTable::update($ledgerId, [
					'STATUS' => DeliveryTable::STATUS_DONE,
					'OUTCOME' => DeliveryTable::OUTCOME_REFUSED,
					'REASON' => 'validation',
					'PROCESSED_TIME' => new DateTime(),
				]);
			}

			if (((int)($state['EDIT_FENCE_STATE'] ?? 0) === 2 && $recoveryRecord === null)
				|| !$this->matchesDelivery($delivery, $payload) || !$file
				|| (int)$state['SESSION_TYPE'] !== DocumentSession::TYPE_EDIT || (int)$state['VERSION_ID'] > 0)
			{
				return $this->failure(
					'The saved document scope is not writable.', delivery: $delivery,
					stage: 'write_version', reason: 'scope_unwritable',
				);
			}
			if ($this->isApplied($delivery))
			{
				return new Result();
			}
			$forgotten = $source === 'forgotten' && $delivery['SNAPSHOT_SEQ'] !== null;
			$deferred = $forgotten
				? $this->queryDeferredSaves($delivery, '<=')->setSelect(['SNAPSHOT_SEQ'])
					->setOrder(['SNAPSHOT_SEQ' => 'DESC'])->setLimit(1)->fetch()
				: null;
			if ($deferred && (int)$deferred['SNAPSHOT_SEQ'] === (int)$delivery['SNAPSHOT_SEQ'])
			{
				$writingLedger = true;
				$waiting = DeliveryTable::update($ledgerId, ['REASON' => DeliveryTable::REASON_FORGOTTEN_REPLAY]);
				if (!$waiting->isSuccess())
				{
					return $waiting;
				}
				$failure = $this->failure(
					'A protected final save is still pending.', delivery: $delivery,
					stage: 'write_version', reason: 'older_save_in_trash',
				);

				return (new Result())->setData(['retryFailure' => $failure]);
			}
			$placement = $this->classifyPlacement($delivery, $payload);
			$recovery = $this->getForgottenRecovery($state, $payload, $placement, (int)$file->getRealObjectId());
			$historical = $recovery['historical'];
			$knownIdentity = ($placement['identityKnown'] ?? false) && !$placement['legacy'];
			$rejection = $knownIdentity ? $this->repository->getPlacementRejection($state, $placement) : null;
			$knownScope = $knownIdentity && $this->repository->matchesDeliveryNamespace($state, $delivery);
			// The platform vouches that every newer room already holds this snapshot, so a closed earlier room
			// of the shared document may still write it.
			$priorRoomClaim = $knownScope && ($placement['newerRoomsContainSnapshot'] ?? false)
				&& SharedSessionScope::version($state) === 1
				&& $this->repository->isKnownHistoricalPlacement($state, $placement['editorKey'], $placement['rev']);
			$recoveryCopy = $recovery['copy'] || $recoveryRecord !== null;
			$preserveRestoredForgotten = $forgotten
				&& ($deferred || $this->mayOverlapRestoredSave($state, $delivery, $payload));
			$preserveForgotten = $recoveryCopy || $preserveRestoredForgotten;
			if ($knownScope && $rejection === 'foreign_scope' && WebhookEventPolicy::isNonFinalForgotten($payload)
				&& !$recovery['copy'] && !$preserveRestoredForgotten)
			{
				$writingLedger = true;
				return $this->markIgnored($ledgerId, DeliveryTable::REASON_CONFIRMED_OLDER_REVISION, $delivery);
			}
			if ($recoveryRecord !== null)
			{
				$receipt = $recoveryRecord['receipt'];
				if (!$knownScope || (!$historical && (
					$placement['editorKey'] !== $receipt['editor_key'] || $placement['rev'] !== $receipt['rev']
				)))
				{
					return $this->failure(
						'The saved snapshot does not match the preserved placement.', 'validation', $delivery,
						'write_version', 'snapshot_identity_mismatch',
					);
				}
			}
			if (($delivery['OUTCOME'] ?? null) === DeliveryTable::OUTCOME_IGNORED
				&& ($delivery['REASON'] ?? null) === 'foreign_scope' && !$historical && !$priorRoomClaim)
			{
				return $this->failure(
					'The earlier document revision could not be verified.', delivery: $delivery,
					stage: 'scope', reason: 'scope_unwritable',
				);
			}

			if ($file->isDeleted() && !$preserveForgotten)
			{
				return $this->failure(
					'The saved document scope is not writable.', delivery: $delivery,
					stage: 'write_version', reason: 'file_in_trash_undeferred',
				);
			}
			$coversDeferredSave = $this->supportsSavedApplyAck && $recoveryRecord === null
				&& in_array($source, ['save', 'forcesave'], true);
			$previous = $this->getPreviousSnapshot($state, $delivery);
			if ($previous)
			{
				$writingLedger = true;
				return $this->markApplied($ledgerId, $previous, $delivery, $coversDeferredSave, stateId: (int)$state['ID']);
			}
			if (!$recoveryCopy && $this->isStaleSnapshot($state, $delivery))
			{
				$writingLedger = true;
				return $this->markIgnored($ledgerId, 'stale_snapshot', $delivery);
			}
			$priorRoomApplied = $priorRoomClaim && $rejection === 'foreign_scope'
				&& (int)$delivery['SNAPSHOT_SEQ'] > (int)$state['LAST_SNAPSHOT_SEQ'];
			if ($rejection !== null && !$priorRoomApplied && !(
				$preserveForgotten && $rejection === 'foreign_scope'
				&& ($historical || $this->scopeResolver->findOriginatingEditSession(
					$state, $placement['editorKey'], $placement['rev'],
				) !== null)
			))
			{
				$writingLedger = true;
				return $this->markIgnored($ledgerId, $rejection, $delivery);
			}
			$fileId = (int)($stagedFile['ID'] ?? 0);
			if ($fileId <= 0 || $fileId !== (int)$delivery['STAGED_FILE_ID'] || $hashedFileId !== $fileId || $hash === null)
			{
				return $this->failure(
					'The staged saved document is unavailable.', delivery: $delivery,
					stage: 'write_version', reason: 'staged_file_missing',
				);
			}
			if (!$hash->isSuccess())
			{
				return $hash;
			}
			$sha256 = $hash->getData()['sha256'];
			$exact = $delivery['SNAPSHOT_SEQ'] !== null
				? $this->repository->getSnapshot($state['HOST_DOC_KEY'], (int)$delivery['SNAPSHOT_SEQ'])
				: null;
			if ($exact && $recoveryRecord === null && $this->isProvenEquivalentSave($payload, $exact, $sha256))
			{
				$writingLedger = true;
				return $this->markApplied(
					$ledgerId, $exact, $delivery, $coversDeferredSave,
					in_array($exact['SOURCE'], ['save', SavedSnapshotTable::SOURCE_SAVE_AFTER_TRASH], true)
						? DeliveryTable::REASON_FORGOTTEN_REPLAY : null,
					stateId: (int)$state['ID'],
				);
			}
			if ($exact && $recoveryRecord === null)
			{
				return $this->failure(
					'Snapshot belongs to another delivery.', 'snapshot_ownership_unknown', $delivery,
					'write_version', 'snapshot_identity_mismatch',
				);
			}
			$stagedFile = \CFile::GetFileArray($fileId);
			if (!$stagedFile)
			{
				return $this->failure('The staged saved document is unavailable.', delivery: $delivery,
					stage: 'write_version', reason: 'staged_file_missing');
			}
			if (!$coversDeferredSave && !$forgotten && (int)$delivery['SNAPSHOT_SEQ'] > 1
				&& $this->queryDeferredSaves($delivery, '<')->setSelect(['SNAPSHOT_SEQ'])->setLimit(1)->fetch())
			{
				return $this->failure(
					'A protected final save is still pending.', delivery: $delivery,
					stage: 'write_version', reason: 'older_save_in_trash',
				);
			}
			$scope = $this->scopeResolver->resolveState($state['HOST_DOC_KEY']);
			if (!$scope->isSuccess())
			{
				$this->logFailure($delivery, 'scope', 'unknown_failure', fn(): array => $scope->getErrors());

				return $scope;
			}
			$departing = $this->source?->departing === true;
			$late = $recovery['legacyAfterShared'] || ($departing
				&& $this->repository->hasEditStateInCurrentNamespace((int)$file->getRealObjectId()));
			$conflict = $late || (bool)$state['CONFLICTED'] || (int)$state['EXPECTED_FILE_ID'] !== (int)$file->getFileId()
				|| (int)$state['EXPECTED_CONTENT_VERSION'] !== (int)$file->getGlobalContentVersion()
				|| (string)$state['EXPECTED_ETAG'] !== (string)$file->getEtag();
			$users = $payload['users'] ?? null;
			$subject = is_array($users) ? ($users[0] ?? null) : null;
			$copyEditor = ($conflict || $preserveForgotten) && $knownScope && is_string($subject)
				? (new CopyOwner($this->repository))->resolveLastEditor(
					$state, $file, $subject, $placement['editorKey'], $placement['rev'],
					$placement['newerRoomsContainSnapshot'] ?? false, $departing ? $this->source->namespace : null,
				)
				: null;
			$knownOwnerRequired = $recoveryRecord !== null || $replayingRetainedSave;
			$ownerId = $copyEditor ?? (!$knownOwnerRequired
				? $this->resolveOwner($file, $this->scopeResolver->iterateSessions($state['HOST_DOC_KEY'], $state))
				: $this->scopeResolver->findReadableOriginatingOwner(
					$state, $file, $placement['editorKey'], $placement['rev'],
				));
			if ($knownOwnerRequired && $ownerId === null)
			{
				return $this->failure(
					'The originating editor cannot read the saved document.', delivery: $delivery,
					stage: 'write_version', reason: 'owner_missing',
				);
			}
			$policy = $placement;
			$participantFallbackUsed = false;
			if ($ownerId <= 0)
			{
				if ($policy['identityKnown'] ?? false)
				{
					$ownerId = $this->resolveFallbackOwner(
						$file,
						$this->scopeResolver->iterateGenerationSessions(
							$state['HOST_DOC_KEY'], $state, $policy['editorKey'], $policy['rev'],
						),
					);
				}
				if ($ownerId <= 0)
				{
					$ownerId = $this->resolveFallbackOwner(
						$file,
						$this->scopeResolver->iterateSessions($state['HOST_DOC_KEY'], $state),
					);
				}
				$participantFallbackUsed = $ownerId > 0;
			}
			if ($ownerId <= 0)
			{
				$failure = $this->failure(
					'A trusted saved document owner is unavailable.', delivery: $delivery,
					stage: 'write_version', reason: 'owner_missing',
					details: fn(): array => $this->scopeDetails($state) + [
						'owner_candidates' => $this->getOwnerCandidatesAfterFallback(),
						'owner_candidates_truncated' => $this->ownerCandidatesExamined > count($this->ownerCandidates),
						'candidates_total_examined' => $this->ownerCandidatesExamined,
					],
				);
				if (
					$canRecordRefusal
					&& $delivery['STATUS'] === DeliveryTable::STATUS_STAGED
					&& $delivery['REASON'] === DeliveryTable::REASON_FILE_IN_TRASH
				)
				{
					$writingLedger = true;
				$update = DeliveryTable::update($ledgerId, ['REASON' => DeliveryTable::REASON_DEFERRED_OWNER_MISSING]);

					return $update->isSuccess()
						? (new Result())->setData(['retryFailure' => $failure])
						: (new Result())->addErrors($update->getErrors());
				}

				return $failure;
			}
			if (!$preserveForgotten && !$priorRoomApplied
				&& ($placement['identityKnown'] ?? false) && !$placement['legacy'])
			{
				$advanced = (new SessionRegistry($this->repository))->advanceTerminalPlacementLocked(
					$state, $placement['editorKey'], $placement['rev'],
				);
				if (!$advanced->isSuccess())
				{
					return $advanced;
				}
				if (!($advanced->getData()['accepted'] ?? false))
				{
					return $this->markIgnored($ledgerId, $advanced->getData()['reason'] ?? 'foreign_scope', $delivery);
				}
			}
			$stateFields = [];
			$disableJoin = $late || ($departing && $conflict)
				|| !$this->joinPolicy->isAllowed(
					$state['HOST_DOC_KEY'],
					(int)$file->getRealObjectId(),
					$this->getDeferredJoinSessions($state, $delivery, $payload),
				);
			if (array_key_exists('TERMINAL_PROOF', $state) && !$preserveForgotten)
			{
				$stateFields['TERMINAL_PROOF'] = null;
			}
			if ($conflict || $preserveForgotten)
			{
				$copyId = $preserveForgotten ? 0 : (int)$state['CONFLICT_OBJECT_ID'];
				$authorId = ($preparedCopyAuthor['copyId'] ?? null) === $copyId
					? $preparedCopyAuthor['authorId']
					: null
				;
				$save = $this->saveConflictCopy(
					$file,
					$stagedFile,
					$ownerId,
					$copyId,
					$participantFallbackUsed || $copyEditor !== null,
					$preserveForgotten || $disableJoin,
					$this->conflictCopyAuditOptions($state, $placement, $payload, $authorId),
				);
				if (!$save->isSuccess())
				{
					$this->logFailure($delivery, 'write_version', 'unknown_failure', fn(): array => $save->getErrors());

					return $save;
				}
				$saved = $save->getData();
				$resultFile = $saved['file'];
				$versionId = $saved['versionId'];
				if (!$preserveForgotten)
				{
					$stateFields += ['CONFLICTED' => 1, 'CONFLICT_OBJECT_ID' => (int)$resultFile->getId()];
				}
			}
			else
			{
				$participantId = SharedSessionScope::version($state) === 1
					? WebhookEventPolicy::resolveSharedVersionAuthorId(
						$payload, new SessionRegistry($this->repository), 0,
					)
					: WebhookEventPolicy::resolveVersionAuthorId($payload, $this->participantUserIds($state), 0)
				;
				$writeOptions = $this->versionWriteOptions($state, $policy, $payload, $participantId);
				$version = $file->addVersion($stagedFile, $participantId ?: $ownerId, $disableJoin, $writeOptions);
				if (!$version || (int)$file->getFileId() !== $fileId)
				{
					$modelReason = !$version ? SaveFailureDiagnostic::reasonFromErrors($file->getErrors()) : null;
					$reason = match ($modelReason)
					{
						'format_restricted', 'quota_exceeded' => $modelReason,
						default => 'version_write_failed',
					};

					return $this->failure(
						'Could not apply the saved document version.',
						$reason === 'format_restricted' ? 'format_restricted' : 'vibeoffice_saved_write_failed',
						$delivery, 'write_version', $reason,
					);
				}
				$resultFile = $file;
				$versionId = (int)$version->getId();
				$stateFields += [
					'EXPECTED_FILE_ID' => (int)$file->getFileId(),
					'EXPECTED_CONTENT_VERSION' => (int)$file->getGlobalContentVersion(),
					'EXPECTED_ETAG' => (string)$file->getEtag(),
				];
			}
			if ($priorRoomApplied && array_key_exists('TERMINAL_PROOF', $stateFields))
			{
				$stateFields['TERMINAL_PROOF'] = $this->repository->getTerminalProofAfterPriorRoomSave(
					$state, $stateFields,
				);
			}
			$receiptSource = $source ?? 'legacy';
			if ($coversDeferredSave
				&& (in_array($delivery['REASON'], DeliveryTable::DEFERRED_TRASH_SAVE_REASONS, true)
					|| ((int)$delivery['SNAPSHOT_SEQ'] > 1
						&& $this->queryDeferredSaves($delivery, '<')->setSelect(['SNAPSHOT_SEQ'])->setLimit(1)->fetch())))
			{
				$receiptSource = $source === 'save'
					? SavedSnapshotTable::SOURCE_SAVE_AFTER_TRASH : SavedSnapshotTable::SOURCE_FORCESAVE_AFTER_TRASH;
			}
			$receipt = [
				'RESULT_OBJECT_ID' => (int)$resultFile->getId(),
				'RESULT_VERSION_ID' => $versionId,
				'RESULT_CONTENT_VERSION' => (int)$resultFile->getGlobalContentVersion(),
				'CONTENT_SHA256' => $sha256,
				'SOURCE' => $receiptSource,
			];
			$writingLedger = true;
			if (!$preserveForgotten && $delivery['SNAPSHOT_SEQ'] !== null)
			{
				$insert = SavedSnapshotTable::add($receipt + [
					'HOST_DOC_KEY' => $state['HOST_DOC_KEY'], 'SNAPSHOT_SEQ' => (int)$delivery['SNAPSHOT_SEQ'],
					'DELIVERY_ID' => (int)$delivery['DELIVERY_ID'],
				]);
				if (!$insert->isSuccess())
				{
					$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

					return (new Result())->addErrors($insert->getErrors());
				}
				$stateFields['LAST_SNAPSHOT_SEQ'] = (int)$delivery['SNAPSHOT_SEQ'];
			}
			$appliedAt = new DateTime();
			$stateFields['UPDATED_TIME'] = $appliedAt;
			$update = DocumentStateTable::update((int)$state['ID'], $stateFields);
			if (!$update->isSuccess())
			{
				$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

				return (new Result())->addErrors($update->getErrors());
			}

			$applied = $this->markApplied(
				$ledgerId, $receipt, $delivery, $coversDeferredSave,
				match (true)
				{
					$preserveForgotten => DeliveryTable::REASON_FORGOTTEN_COPY,
					$conflict && ($late || $departing || $forgotten) => DeliveryTable::REASON_STALE_SESSION_COPY,
					default => null,
				},
				$appliedAt,
				(int)$state['ID'],
			);

			return $priorRoomApplied && $applied->isSuccess()
				? $applied->setData(['priorRoomApplied' => true] + $applied->getData())
				: $applied;
		}, lockObject: true, auditFileChanges: true);

		$trashSave = $result->getData()['trashSave'] ?? null;
		if ($result->isSuccess() && $trashSave !== null)
		{
			return (new Result())
				->addError(new Error('The saved document is in the trash.', WebhookProcessor::ERROR_SAVED_FILE_IN_TRASH,
					$trashSave))
				->setData(['firstTrashDeferral' => $result->getData()['firstTrashDeferral']])
			;
		}

		if ($writingLedger && $result instanceof DatabaseFailureResult)
		{
			return $result->atStage('ledger');
		}

		return $result->isSuccess() ? ($result->getData()['retryFailure'] ?? $result) : $result;
	}

	public function complete(int $ledgerId, ?array $generation = null): Result
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$delivery = $this->getDelivery($ledgerId);
			if (!$delivery || !$this->isApplied($delivery) || (int)$delivery['NOTIFIED'] === 1
				|| DeliveryTable::isSavedNotificationSkipped($delivery))
			{
				return $this->completeNotification($ledgerId, $generation, $delivery);
			}

			// MySQL 5.6 keeps one named lock per connection. Notification can also lock the document on primary.
			$connection = $pool->getConnection(self::NOTIFICATION_LOCK_CONNECTION)
				?? $pool->cloneConnection(ConnectionPool::DEFAULT_CONNECTION_NAME, self::NOTIFICATION_LOCK_CONNECTION);
			$lockName = SavedSnapshotCompletion::getNotificationLockName($delivery);
			if (!$connection->lock($lockName, 0))
			{
				return (new Result())->addError(new Error('Saved notification is already in progress.', 'lock_timeout'));
			}
			try
			{
				return $this->completeNotification($ledgerId, $generation, $this->getDelivery($ledgerId));
			}
			finally
			{
				$connection->unlock($lockName);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function completeNotification(int $ledgerId, ?array $generation, ?array $delivery): Result
	{
		if (!$delivery || !$this->isApplied($delivery))
		{
			return $this->failure(
				'The saved document has not been applied.', delivery: $delivery,
				stage: 'notify', reason: 'scope_unwritable',
			);
		}
		if ($generation !== null && (
			($generation['hostDocKey'] ?? null) !== $delivery['HOST_DOC_KEY']
			|| !is_string($generation['editorKey'] ?? null) || $generation['editorKey'] === ''
			|| strlen($generation['editorKey']) > 255 || !is_int($generation['rev'] ?? null)
			|| $generation['rev'] < 0 || $generation['rev'] > 2_147_483_647
		))
		{
			return $this->failure(
				'Invalid saved notification generation.', delivery: $delivery,
				stage: 'notify', reason: 'validation_failed',
			);
		}
		if (DocumentStateRepository::isDocumentLocked($delivery['HOST_DOC_KEY']))
		{
			return $this->failure(
				'Saved notifications require the content commit.', delivery: $delivery,
				stage: 'notify', reason: 'scope_unwritable',
			);
		}
		if (DeliveryTable::isSavedNotificationSkipped($delivery))
		{
			return new Result();
		}
		if (!(int)$delivery['NOTIFIED'])
		{
			$resolved = (new SavedSnapshotCompletion())->resolve($delivery);
			if (!$resolved->isSuccess())
			{
				return $resolved;
			}
			$completion = $resolved->getData();
			if (!$completion['notified'])
			{
				$resultObjectId = (int)$delivery['RESULT_OBJECT_ID'];
				if ($generation !== null && !File::loadById($resultObjectId))
				{
					$skip = $this->completeMissingNotification($delivery);
					if ($skip !== null)
					{
						return $skip;
					}
				}
				$scope = $generation === null
					? $this->scopeResolver->resolve($delivery['HOST_DOC_KEY'])
					: $this->scopeResolver->resolveRecipients($delivery['HOST_DOC_KEY'], $generation['editorKey'], $generation['rev']);
				if (!$scope->isSuccess())
				{
					$this->logFailure($delivery, 'notify', 'unknown_failure', fn(): array => $scope->getErrors());

					return $scope;
				}
				$state = $scope->getData()['state'];
				$sessions = $scope->getData()['sessions'];
				$originalObjectId = (int)($state['OBJECT_ID'] ?? 0);
				$original = $originalObjectId > 0 ? File::loadById($originalObjectId) : null;
				$file = $resultObjectId === $originalObjectId ? $original : File::loadById($resultObjectId);
				if (!$file && $generation !== null && $resultObjectId === $originalObjectId)
				{
					$skip = $this->completeMissingNotification($delivery);
					if ($skip !== null)
					{
						return $skip;
					}
				}
				if (!$file || $originalObjectId <= 0)
				{
					return $this->failure(
						'The saved notification document is unavailable.', delivery: $delivery,
						stage: 'notify', reason: 'file_missing',
						details: fn(): array => $this->notificationDetails($state, $delivery, $original, $file, $generation),
					);
				}
				if ((int)$file->getId() !== $originalObjectId)
				{
					$notify = $this->notifier->notify(
						$original, $file, (int)$file->getCreatedBy(), $completion['copyReason'], $sessions, $originalObjectId,
					);
					if (!$notify->isSuccess())
					{
						$this->logFailure(
							$delivery, 'notify', 'notification_failed',
							details: fn(): array => $this->notificationDetails($state, $delivery, $original, $file, $generation),
						);

						return $notify;
					}
				}
				else
				{
					$versionId = (int)$delivery['RESULT_VERSION_ID'];
					Application::getInstance()->addBackgroundJob(static function () use ($file, $versionId): void {
						$version = $versionId > 0 ? Version::loadById($versionId) : null;
						if ($version)
						{
							$file->commentAttachedObjects($version);
						}
					});
					$addresses = [];
					foreach ($sessions as $session)
					{
						$address = $session->getUserId() . ':' . $session->getExternalHash();
						if (isset($addresses[$address]))
						{
							continue;
						}
						$addresses[$address] = true;
						Driver::getInstance()->sendEvent(
							$session->getUserId(), 'vibeoffice', $this->buildSavedNotificationPayload($file, $session),
						);
					}
				}
			}
			try
			{
				if (!$completion['notified'] && empty($completion['skipped']) && $completion['ownerLedgerId'] !== $ledgerId)
				{
					$marked = $this->markNotificationOwner($completion['ownerLedgerId'], (string)$delivery['HOST_DOC_KEY']);
					if ($marked instanceof DatabaseFailureResult)
					{
						return $marked->atStage('ledger');
					}
					if (!$marked->isSuccess())
					{
						$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

						return (new Result())->addErrors($marked->getErrors());
					}
				}
				$update = DeliveryTable::update($ledgerId, ['NOTIFIED' => 1]);
			}
			catch (\Throwable $exception)
			{
				$failure = $this->getLedgerExceptionResult($exception);
				if ($failure !== null)
				{
					return $failure;
				}

				throw $exception;
			}
			if (!$update->isSuccess())
			{
				$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

				return (new Result())->addErrors($update->getErrors());
			}
		}

		return new Result();
	}

	private function markNotificationOwner(int $ownerLedgerId, string $key): Result
	{
		if (!HostDocumentKey::isStable($key))
		{
			return DeliveryTable::update($ownerLedgerId, ['NOTIFIED' => 1]);
		}

		return $this->repository->withPrimaryTransaction(function () use ($ownerLedgerId): Result {
			$owner = $this->getDelivery($ownerLedgerId, lock: true);
			if ($owner && DeliveryTable::isSavedNotificationSkipped($owner))
			{
				return new Result();
			}

			return DeliveryTable::update($ownerLedgerId, ['NOTIFIED' => 1]);
		});
	}

	private function completeMissingNotification(array $delivery): ?Result
	{
		$result = (new SavedNotificationSkip($this->repository))->trySkip($delivery);
		if (!$result->isSuccess())
		{
			return $result;
		}
		if (!$result->getData()['skipped'])
		{
			return null;
		}
		$this->logNotificationSkipped($delivery);

		return new Result();
	}

	private function logNotificationSkipped(array $delivery): void
	{
		try
		{
			($this->diagnosticLogger ?? LoggerProvider::get('disk.vibeoffice.webhook'))->info(
				'vibeoffice webhook diagnostic',
				[
					'operation' => 'saved',
					'code' => 'notification_skipped',
					'event' => WebhookProcessor::EVENT_SAVED,
					'stage' => 'notify',
					'reason_code' => DeliveryTable::REASON_NOTIFICATION_RESULT_DELETED,
					'delivery_id' => $delivery['DELIVERY_ID'],
					'delivery_outcome' => $delivery['OUTCOME'],
					'delivery_notified' => false,
					'snapshot_seq' => $delivery['SNAPSHOT_SEQ'],
					'result_object_id' => $delivery['RESULT_OBJECT_ID'],
					'result_version_id' => $delivery['RESULT_VERSION_ID'],
				],
			);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the saved document result.
		}
	}

	private function buildSavedNotificationPayload(File $file, DocumentSession $session): array
	{
		return [
			'object' => ['id' => (int)$file->getId()],
			'documentSession' => ['hash' => $session->getExternalHash()],
			'event' => 'saved',
		];
	}

	private function markApplied(
		int $ledgerId,
		array $receipt,
		array $delivery,
		bool $coversDeferredSave,
		?string $reason = null,
		?DateTime $appliedAt = null,
		?int $stateId = null,
	): Result
	{
		$update = DeliveryTable::update($ledgerId, [
			'STATUS' => DeliveryTable::STATUS_APPLIED,
			'OUTCOME' => DeliveryTable::OUTCOME_APPLIED,
			'REASON' => $reason,
			'RESULT_OBJECT_ID' => (int)$receipt['RESULT_OBJECT_ID'],
			'RESULT_VERSION_ID' => $receipt['RESULT_VERSION_ID'],
			'RESULT_CONTENT_VERSION' => $receipt['RESULT_CONTENT_VERSION'] ?? null,
			'NOTIFIED' => 0,
		]);

		if (!$update->isSuccess())
		{
			$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

			return (new Result())->addErrors($update->getErrors());
		}
		if ($reason !== DeliveryTable::REASON_FORGOTTEN_COPY && (int)$delivery['SNAPSHOT_SEQ'] > 1)
		{
			$closed = $this->repository->closeSupersededOpenDeliveries(
				$delivery['HOST_DOC_KEY'], (int)$delivery['SNAPSHOT_SEQ'], (int)$delivery['DELIVERY_ID'], $appliedAt,
			);
			if (!$closed->isSuccess())
			{
				$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

				return $closed;
			}
			$processedTime = $closed->getData()['processedTime'] ?? null;
			if ($appliedAt === null && $stateId !== null && $stateId > 0
				&& (int)($closed->getData()['closedCount'] ?? 0) > 0 && $processedTime instanceof DateTime)
			{
				$touched = DocumentStateTable::update($stateId, ['UPDATED_TIME' => $processedTime]);
				if (!$touched->isSuccess())
				{
					$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

					return (new Result())->addErrors($touched->getErrors());
				}
			}
		}
		if (!$coversDeferredSave || (int)$delivery['SNAPSHOT_SEQ'] <= 1)
		{
			return new Result();
		}

		$olderDeferred = $this->queryDeferredSaves($delivery, '<')->setSelect(['*'])->fetchAll();
		if ($olderDeferred && $receipt['SOURCE'] === 'forcesave')
		{
			// A final callback can reuse the receipt of a previously applied force-save.
			$updated = SavedSnapshotTable::update(
				['HOST_DOC_KEY' => $delivery['HOST_DOC_KEY'], 'SNAPSHOT_SEQ' => (int)$delivery['SNAPSHOT_SEQ']],
				['SOURCE' => SavedSnapshotTable::SOURCE_FORCESAVE_AFTER_TRASH],
			);
			if (!$updated->isSuccess())
			{
				return $updated;
			}
		}
		foreach ($olderDeferred as $row)
		{
			$ignored = $this->markIgnored((int)$row['ID'], 'stale_snapshot', $row);
			if (!$ignored->isSuccess())
			{
				return $ignored;
			}
		}

		return new Result();
	}

	private function queryDeferredSaves(array $delivery, string $operator): Query
	{
		return DeliveryTable::queryDeferredTrashSaves($delivery['HOST_DOC_KEY'])
			->where('SNAPSHOT_SEQ', $operator, (int)$delivery['SNAPSHOT_SEQ']);
	}

	private function mayOverlapRestoredSave(array $state, array $delivery, array $payload): bool
	{
		$restored = SavedSnapshotTable::query()->setSelect(['RESULT_OBJECT_ID', 'RESULT_CONTENT_VERSION'])
			->where('HOST_DOC_KEY', $delivery['HOST_DOC_KEY'])
			->where('SNAPSHOT_SEQ', '<', (int)$delivery['SNAPSHOT_SEQ'])
			->whereIn('SOURCE', [
				SavedSnapshotTable::SOURCE_SAVE_AFTER_TRASH, SavedSnapshotTable::SOURCE_FORCESAVE_AFTER_TRASH,
			])
			->setOrder(['SNAPSHOT_SEQ' => 'DESC'])->setLimit(1)->fetch();
		if (!$restored)
		{
			return false;
		}
		$classification = (new WebhookEventPolicy())->classify($delivery['EVENT'], $payload);
		$policy = $classification->getData();
		if (!$classification->isSuccess() || !$policy['identityKnown']
			|| $policy['finalization'] !== WebhookEventPolicy::FINALIZATION_SEPARATE
			|| (int)$restored['RESULT_OBJECT_ID'] !== (int)$state['OBJECT_ID']
			|| $restored['RESULT_CONTENT_VERSION'] === null)
		{
			return true;
		}
		$session = $this->scopeResolver->findOriginatingEditSession($state, $policy['editorKey'], $policy['rev']);
		$metadata = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
		$baseline = $metadata[DocumentSessionManager::CONTEXT_VO_OPENED_CONTENT_VERSION_KEY] ?? null;

		return ($metadata['editor_key'] ?? null) !== $policy['editorKey']
			|| ($metadata['rev'] ?? null) !== $policy['rev']
			|| !is_int($baseline)
			|| $baseline < (int)$restored['RESULT_CONTENT_VERSION'];
	}

	private function canDeferTrashSave(
		array $state,
		File $file,
		array $delivery,
		array $payload,
		int $hashedFileId,
		?Result $hash,
	): bool
	{
		$seq = (int)$delivery['SNAPSHOT_SEQ'];
		if (
			($payload['source'] ?? null) !== 'save'
			|| (int)($state['EDIT_FENCE_STATE'] ?? 0) === 2
			|| $delivery['EVENT'] !== WebhookProcessor::EVENT_SAVED
			|| (int)$delivery['DELIVERY_ID'] <= 0
			|| $seq <= (int)$state['LAST_SNAPSHOT_SEQ']
			|| $delivery['STATUS'] !== DeliveryTable::STATUS_STAGED
			|| !in_array($delivery['OUTCOME'], [null, ''], true)
			|| !in_array($delivery['REASON'], [null, '', ...DeliveryTable::DEFERRED_TRASH_SAVE_REASONS], true)
			|| !empty($delivery['RESULT_OBJECT_ID'])
			|| !empty($delivery['RESULT_VERSION_ID'])
			|| (int)$delivery['NOTIFIED'] !== 0
			|| $hashedFileId <= 0
			|| $hashedFileId !== (int)$delivery['STAGED_FILE_ID']
			|| !$hash?->isSuccess()
			|| (int)$file->getId() !== (int)$state['OBJECT_ID']
			|| !HostDocumentKey::matchesStableEditScope($state, $delivery['HOST_DOC_KEY'])
		)
		{
			return false;
		}

		$classification = (new WebhookEventPolicy())->classify($delivery['EVENT'], $payload);
		$policy = $classification->getData();

		return $classification->isSuccess() && !$policy['legacy'] && $policy['identityKnown']
			&& $this->repository->acceptsPlacement($state, $policy)
			&& $this->repository->getSnapshot($delivery['HOST_DOC_KEY'], $seq) === null;
	}

	private function getDeferredJoinSessions(array $state, array $delivery, array $payload): iterable
	{
		if (
			!in_array($delivery['REASON'], DeliveryTable::DEFERRED_TRASH_SAVE_REASONS, true)
			|| ($payload['source'] ?? null) !== 'save'
		)
		{
			return;
		}

		$classification = (new WebhookEventPolicy())->classify($delivery['EVENT'], $payload);
		$policy = $classification->getData();
		if ($classification->isSuccess() && $policy['identityKnown'])
		{
			yield from $this->scopeResolver->iterateGenerationSessions(
				$state['HOST_DOC_KEY'], $state, $policy['editorKey'], $policy['rev'],
			);
		}
	}

	private function getPreviousSnapshot(array $state, array $delivery): ?array
	{
		$seq = $delivery['SNAPSHOT_SEQ'];
		if ($seq === null)
		{
			return null;
		}
		$receipt = $this->repository->getSnapshot($state['HOST_DOC_KEY'], (int)$seq);

		return $receipt && (int)$receipt['DELIVERY_ID'] === (int)$delivery['DELIVERY_ID'] ? $receipt : null;
	}

	private function isStaleSnapshot(array $state, array $delivery): bool
	{
		return $delivery['SNAPSHOT_SEQ'] !== null
			&& $state['LAST_SNAPSHOT_SEQ'] !== null
			&& (int)$delivery['SNAPSHOT_SEQ'] < (int)$state['LAST_SNAPSHOT_SEQ'];
	}

	private function classifyPlacement(array $delivery, array $payload): array
	{
		$classification = (new WebhookEventPolicy())->classify($delivery['EVENT'], $payload);

		return $classification->isSuccess() ? $classification->getData() : [];
	}

	/** @return array{historical: bool, legacyAfterShared: bool, copy: bool} */
	private function getForgottenRecovery(array $state, array $payload, array $placement, int $realObjectId): array
	{
		$legacyScope = SharedSessionScope::version($state) === 0;
		$legacyAfterShared = $legacyScope && $this->repository->hasSharedEditMarker($realObjectId);
		$nonFinalForgotten = ($legacyScope || SaveRecoveryReference::readCopyRecord($state) !== null)
			&& ($placement['identityKnown'] ?? false) && WebhookEventPolicy::isNonFinalForgotten($payload);
		// Import order alone cannot tell which snapshot contains the later edits.
		$historical = $nonFinalForgotten && $this->repository->isKnownHistoricalPlacement(
			$state, $placement['editorKey'], $placement['rev'],
		);

		return [
			'historical' => $historical,
			'legacyAfterShared' => $legacyAfterShared,
			'copy' => $historical || ($nonFinalForgotten && $legacyAfterShared),
		];
	}

	private function isProvenEquivalentSave(array $payload, array $receipt, string $sha256): bool
	{
		$source = strtolower((string)($payload['source'] ?? ''));
		$equivalent = match ($receipt['SOURCE'])
		{
			'forcesave', SavedSnapshotTable::SOURCE_FORCESAVE_AFTER_TRASH => in_array($source, ['save', 'forgotten'], true),
			'save', SavedSnapshotTable::SOURCE_SAVE_AFTER_TRASH => $source === 'forgotten',
			default => false,
		};
		if (!$equivalent || ($receipt['DELIVERY_ID'] ?? null) === null || (int)($receipt['RESULT_OBJECT_ID'] ?? 0) <= 0)
		{
			return false;
		}
		return $this->snapshotProofResolver->matches($receipt, $sha256);
	}

	private function markIgnored(int $ledgerId, string $reason, array $delivery): Result
	{
		$update = DeliveryTable::update($ledgerId, [
			'STATUS' => DeliveryTable::STATUS_DONE,
			'OUTCOME' => DeliveryTable::OUTCOME_IGNORED,
			'REASON' => $reason,
		]);

		if ($update->isSuccess())
		{
			return new Result();
		}
		$this->logFailure($delivery, 'ledger', 'ledger_write_failed');

		return (new Result())->addErrors($update->getErrors());
	}

	private function versionWriteOptions(array $state, array $policy, array $payload, int $participantId): array
	{
		$isShared = SharedSessionScope::version($state) === 1;
		$session = ($policy['identityKnown'] ?? false) && enum_exists(WriteOperationContext::class)
			? $this->scopeResolver->findOriginatingEditSession($state, $policy['editorKey'], $policy['rev'])
			: null
		;
		$options = ['commentAttachedObjects' => false, 'editorSessionAudit' => null];
		if ($participantId > 0 && ($policy['identityKnown'] ?? false))
		{
			$authorId = $isShared
				? (is_string(WebhookEventPolicy::getSingleAuditSubject($payload)) ? $participantId : null)
				: ($session !== null ? WebhookEventPolicy::resolveAuditParticipantId($payload, [$participantId]) : null)
			;
			if ($authorId !== null)
			{
				$options['editorSessionAudit'] = $this->editorSessionAuditData(
					$state['HOST_DOC_KEY'], $policy['editorKey'], $authorId,
				);
			}
		}
		if ($session === null)
		{
			return $options;
		}
		$openingUserId = $session->getUserId();
		if ($openingUserId <= 0 && $isShared)
		{
			$openingUserId = $session->getOwnerId();
		}

		return $options + [
			WriteOperationContext::OPTION_KEY => WriteOperationContext::EditingSession,
			WriteOperationContext::OPTION_KEY_EDITING_SESSION_STARTED_AT => $session->getCreateTime()->getTimestamp(),
			WriteOperationContext::OPTION_KEY_EDITING_SESSION_OWNER_ID => $openingUserId,
		];
	}

	private function prepareConflictCopyAuthor(array $state, array $delivery, array $payload): void
	{
		$copyId = (int)$state['CONFLICT_OBJECT_ID'];
		if ($copyId <= 0 || DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return;
		}

		AuditCaptureService::runFailOpen(function () use ($state, $delivery, $payload, $copyId): Result {
			if (!ServiceLocator::getInstance()->get(AuditAvailabilityService::class)->canCollect())
			{
				return new Result();
			}
			$placement = $this->classifyPlacement($delivery, $payload);
			$options = $this->conflictCopyAuditOptions($state, $placement, $payload);
			$resolveAuthor = $options['editorSessionAudit']['authorId'] ?? null;
			$authorId = $resolveAuthor instanceof \Closure ? $resolveAuthor() : null;
			if ($authorId !== null)
			{
				$this->preparedCopyAuthor = [
					'ledgerId' => (int)$delivery['ID'],
					'copyId' => $copyId,
					'payload' => $payload,
					'authorId' => $authorId,
				];
			}

			return new Result();
		});
	}

	private function conflictCopyAuditOptions(
		array $state,
		array $placement,
		array $payload,
		?int $preparedAuthorId = null,
	): array
	{
		$subject = WebhookEventPolicy::getSingleAuditSubject($payload);
		if (!($placement['identityKnown'] ?? false) || $subject === null)
		{
			return ['editorSessionAudit' => null];
		}
		$hostDocKey = $state['HOST_DOC_KEY'];
		$editorKey = $placement['editorKey'];
		if ($preparedAuthorId !== null)
		{
			return ['editorSessionAudit' => $this->editorSessionAuditData($hostDocKey, $editorKey, $preparedAuthorId)];
		}
		$rev = $placement['rev'];
		$resolveAuthor = function () use (
			$state, $hostDocKey, $editorKey, $rev, $payload, $subject,
		): ?int {
			if (SharedSessionScope::version($state) === 1)
			{
				return is_string($subject)
					? (new SessionRegistry($this->repository))->resolveActorForPlacement(
						$hostDocKey, $subject, $editorKey, $rev,
					)
					: null;
			}
			if ($this->scopeResolver->findOriginatingEditSession($state, $editorKey, $rev) === null)
			{
				return null;
			}

			return WebhookEventPolicy::resolveAuditParticipantId($payload, $this->participantUserIds($state));
		};

		return ['editorSessionAudit' => $this->editorSessionAuditData($hostDocKey, $editorKey, $resolveAuthor)];
	}

	private function editorSessionAuditData(string $hostDocKey, string $editorKey, int|\Closure $authorId): array
	{
		return [
			'editor' => 'vibeoffice',
			'session' => hash('sha256', serialize([$hostDocKey, $editorKey])),
			'authorId' => $authorId,
		];
	}

	/**
	 * Writes the editor result into the conflict copy the state is bound to, and into a fresh copy
	 * of its own when that binding stopped accepting writes. Without the fallback a removed copy
	 * would freeze every later save of the document.
	 */
	private function saveConflictCopy(
		File $file,
		array $stagedFile,
		int $ownerId,
		int $copyId,
		bool $requireSelectedOwner,
		bool $disableJoin,
		array $auditOptions,
	): Result
	{
		$name = ConflictCopyService::getNameForOriginal($file);
		$extension = $file->getExtension();
		$originalObjectId = (int)$file->getId();
		$boundOwnerId = $copyId > 0 ? (int)(File::loadById($copyId)?->getCreatedBy() ?? 0) : 0;
		if ($boundOwnerId > 0 && (!$requireSelectedOwner || $boundOwnerId === $ownerId))
		{
			$save = $this->copyService->save(
				$name, $extension, $stagedFile, $boundOwnerId, $copyId, $disableJoin, $originalObjectId, $auditOptions,
			);
			if ($save->isSuccess()
				|| !$save->getErrorCollection()->getErrorByCode(ConflictCopyService::ERROR_STALE_COPY))
			{
				return $save;
			}
		}

		return $this->copyService->save($name, $extension, $stagedFile, $ownerId, null, $disableJoin, $originalObjectId);
	}

	/**
	 * Users participating in the document, in the scope the state pins. Lazy on purpose: only a
	 * payload naming an author reads them.
	 *
	 * @return \Generator<int>
	 */
	private function participantUserIds(array $state): \Generator
	{
		foreach ($this->scopeResolver->iterateSessions($state['HOST_DOC_KEY'], $state) as $session)
		{
			yield (int)$session->getUserId();
		}
	}

	/** @param iterable<DocumentSession> $sessions */
	private function resolveOwner(File $file, iterable $sessions): int
	{
		$this->ownerCandidates = [];
		$this->ownerCandidatesExamined = 0;
		$userExists = [];
		foreach ($sessions as $session)
		{
			$id = (int)$session->getOwnerId();
			if ($id <= 0)
			{
				$this->recordOwnerCandidate([
					'source' => 'session_owner', 'candidate_id' => $id, 'rejection' => 'invalid_id',
				], $session);

				continue;
			}
			if ($session->isDropPending() && !$session->isDropPendingKeepingSave())
			{
				// the revoke of rights took the save away from the session; it is kept only to repeat the revoke
				$this->recordOwnerCandidate([
					'source' => 'session_owner', 'candidate_id' => $id, 'rejection' => 'save_revoked',
				], $session);

				continue;
			}
			$userExists[$id] ??= UserTable::getRowById($id, ['select' => ['ID']]) !== null;
			if (!$userExists[$id])
			{
				$this->recordOwnerCandidate([
					'source' => 'session_owner', 'candidate_id' => $id,
					'existence' => 'missing', 'rejection' => 'user_missing',
				], $session);

				continue;
			}
			$context = $file->getStorage()->getSecurityContext($id);
			$fileRead = $file->canRead($context);
			$sessionRead = $fileRead ? null : $session->canRead($context);
			$this->recordOwnerCandidate([
				'source' => 'session_owner', 'candidate_id' => $id, 'existence' => 'present',
				'file_read' => $fileRead ? 'allowed' : 'denied',
				'session_read' => $sessionRead === null ? 'not_checked' : ($sessionRead ? 'allowed' : 'denied'),
				'rejection' => $fileRead || $sessionRead ? 'none' : 'read_denied',
			], $session);
			if ($fileRead || $sessionRead)
			{
				return $id;
			}
		}
		$id = (int)$file->getCreatedBy();
		if ($id <= 0)
		{
			$this->recordOwnerCandidate([
				'source' => 'file_created_by', 'candidate_id' => $id, 'rejection' => 'invalid_id',
			]);

			return 0;
		}
		$userExists[$id] ??= UserTable::getRowById($id, ['select' => ['ID']]) !== null;
		if (!$userExists[$id])
		{
			$this->recordOwnerCandidate([
				'source' => 'file_created_by', 'candidate_id' => $id,
				'existence' => 'missing', 'rejection' => 'user_missing',
			]);

			return 0;
		}
		$fileRead = $file->canRead($file->getStorage()->getSecurityContext($id));
		$this->recordOwnerCandidate([
			'source' => 'file_created_by', 'candidate_id' => $id, 'existence' => 'present',
			'file_read' => $fileRead ? 'allowed' : 'denied', 'rejection' => $fileRead ? 'none' : 'read_denied',
		]);

		return $fileRead ? $id : 0;
	}

	private function recordOwnerCandidate(array $candidate, ?DocumentSession $session = null): void
	{
		try
		{
			$this->appendOwnerCandidate($candidate + ['session_id' => $session?->getId()]);
			if ($session !== null)
			{
				$this->appendOwnerCandidate([
					'source' => 'session_user',
					'candidate_id' => $session->getUserId(),
					'session_id' => $session->getId(),
					'rejection' => 'not_evaluated_by_algorithm',
				]);
			}
		}
		catch (\Throwable)
		{
			// Candidate observation must not change owner selection.
		}
	}

	private function getOwnerCandidatesAfterFallback(): array
	{
		return array_map(static function (array $candidate): array {
			if ($candidate['source'] === 'session_user')
			{
				// Fallback evaluated these users; its edit and eligibility checks have no diagnostic facets.
				$candidate['rejection'] = (int)$candidate['candidate_id'] > 0 ? 'not_checked' : 'invalid_id';
			}

			return $candidate;
		}, $this->ownerCandidates);
	}

	private function appendOwnerCandidate(array $candidate): void
	{
		$this->ownerCandidatesExamined++;
		if (count($this->ownerCandidates) < 20)
		{
			$this->ownerCandidates[] = $candidate + [
				'existence' => 'not_checked',
				'eligibility' => 'not_checked',
				'file_read' => 'not_checked',
				'session_read' => 'not_checked',
			];
		}
	}

	private function scopeDetails(array $state): array
	{
		return [
			'source_object_id' => $state['OBJECT_ID'] ?? null,
			'scope_session_type' => $state['SESSION_TYPE'] ?? null,
			'scope_version_id' => $state['VERSION_ID'] ?? null,
			'scope_external_link_id' => $state['EXTERNAL_LINK_ID'] ?? null,
			'scope_generation_present' => !empty($state['CONTENT_GENERATION']),
			'generation_correlation_id' => DiagnosticContext::generationCorrelationId($state['CONTENT_GENERATION'] ?? null),
		];
	}

	private function notificationDetails(
		array $state,
		array $delivery,
		?File $original,
		?File $file,
		?array $generation,
	): array
	{
		$originalId = (int)($state['OBJECT_ID'] ?? 0);
		$resultId = (int)($delivery['RESULT_OBJECT_ID'] ?? 0);

		return $this->scopeDetails($state) + [
			'source_id_valid' => $originalId > 0,
			'source_found' => $original !== null,
			'result_found' => $file !== null,
			'missing_object' => $original === null
				? ($file === null ? 'both' : 'source')
				: ($file === null ? 'result' : 'none'),
			'result_kind' => $originalId <= 0 || $resultId <= 0 ? 'unknown'
				: ($resultId !== $originalId ? 'conflictcopy'
					: ((int)($delivery['RESULT_VERSION_ID'] ?? 0) > 0 ? 'newversion' : 'original')),
			'generation_rev' => $generation['rev'] ?? null,
		];
	}

	/** @param iterable<DocumentSession> $sessions */
	private function resolveFallbackOwner(File $file, iterable $sessions): int
	{
		$unifiedAccess = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
		foreach ($this->getFallbackSessionBatches($sessions) as $batch)
		{
			$ids = [];
			foreach ($batch as $session)
			{
				$id = (int)$session->getUserId();
				if ($id > 0)
				{
					$ids[$id] = $id;
				}
			}
			if ($ids === [])
			{
				continue;
			}
			$users = [];
			$rows = UserTable::query()->setSelect(['ID', 'EXTERNAL_AUTH_ID'])
				->whereIn('ID', array_values($ids))->where('IS_REAL_USER', true)->exec();
			while ($user = $rows->fetch())
			{
				if ($user['EXTERNAL_AUTH_ID'] !== DocumentEditorUser::EXTERNAL_AUTH_ID)
				{
					$users[(int)$user['ID']] = true;
				}
			}
			foreach ($batch as $session)
			{
				$id = (int)$session->getUserId();
				if (!isset($users[$id]))
				{
					continue;
				}
				$context = $file->getStorage()->getSecurityContext($id);
				if ($file->canUpdate($context) || $unifiedAccess->checkUnifiedLinkSource($file, $id)->canEdit())
				{
					return $id;
				}
				if ((int)$session->getExternalLinkId() !== 0 || !$session->getContextRaw())
				{
					continue;
				}
				try
				{
					$opening = $session->getContext();
				}
				catch (SystemException)
				{
					continue;
				}
				if (!$opening || (int)$opening->getExternalLinkId() !== 0)
				{
					continue;
				}
				$openingFile = $opening->getObject();
				if (
					$openingFile
					&& (int)$openingFile->getRealObjectId() === (int)$file->getRealObjectId()
					&& $opening->getAttachedObject()
					&& $session->canEdit($context)
				)
				{
					return $id;
				}
			}
		}

		return 0;
	}

	/** @param iterable<DocumentSession> $sessions */
	private function getFallbackSessionBatches(iterable $sessions): \Generator
	{
		$batch = [];
		foreach ($sessions as $session)
		{
			$batch[] = $session;
			if (count($batch) === self::FALLBACK_SESSION_BATCH_SIZE)
			{
				yield $batch;
				$batch = [];
			}
		}
		if ($batch !== [])
		{
			yield $batch;
		}
	}

	private function getDelivery(int $id, bool $lock = false): ?array
	{
		if ($this->deliveryLoader !== null)
		{
			return ($this->deliveryLoader)($id, $lock);
		}
		$query = DeliveryTable::query()->setSelect(['*'])->where('ID', $id);

		return $lock ? DocumentStateRepository::fetchForUpdate($query) : ($query->fetch() ?: null);
	}

	private function matchesDelivery(?array $delivery, array $payload): bool
	{
		return $delivery && $delivery['HOST_DOC_KEY'] === ($payload['host_doc_key'] ?? null)
			&& (string)$delivery['SNAPSHOT_SEQ'] === (string)($payload['snapshot_seq'] ?? null);
	}

	private function canRefuseReadOnlySnapshot(array $state, array $delivery, array $payload): bool
	{
		$key = $delivery['HOST_DOC_KEY'];
		$generation = $state['CONTENT_GENERATION'] ?? null;
		if ($state['KEY_MODE'] !== HostDocumentKey::MODE_STABLE || $state['HOST_DOC_KEY'] !== $key
			|| (int)$state['OBJECT_ID'] <= 0 || (int)($state['VERSION_ID'] ?? -1) < 0
			|| (int)($state['EXTERNAL_LINK_ID'] ?? -1) < 0
			|| !is_string($generation) || preg_match('/^[a-f0-9]{64}$/D', $generation) !== 1
			|| !HostDocumentKey::isStable($key) || HostDocumentKey::create($state, $generation) !== $key
			|| $delivery['EVENT'] !== WebhookProcessor::EVENT_SAVED || $delivery['STATUS'] !== DeliveryTable::STATUS_STAGED
			|| $delivery['OUTCOME'] !== null || $delivery['REASON'] !== null || (int)$delivery['NOTIFIED'] !== 0
			|| !empty($delivery['RESULT_OBJECT_ID']) || !empty($delivery['RESULT_VERSION_ID'])
			|| !empty($delivery['RESULT_CONTENT_VERSION']))
		{
			return false;
		}

		$classification = (new WebhookEventPolicy())->classify(WebhookProcessor::EVENT_SAVED, $payload);
		$policy = $classification->getData();
		$seq = (int)$delivery['SNAPSHOT_SEQ'];

		return $classification->isSuccess() && !$policy['legacy'] && $policy['identityKnown']
			&& $policy['snapshotSeq'] === $seq && $seq > (int)$state['LAST_SNAPSHOT_SEQ']
			&& $this->repository->getSnapshot($key, $seq) === null;
	}

	private function isApplied(array $delivery): bool
	{
		return in_array($delivery['STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true)
			&& ($delivery['OUTCOME'] ?? null) === DeliveryTable::OUTCOME_APPLIED
			&& (int)$delivery['RESULT_OBJECT_ID'] > 0;
	}

	private function getConfiguration(): Configuration
	{
		return $this->configuration ?? ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
	}

	private function failure(
		string $message,
		string $code = 'vibeoffice_saved_write_failed',
		?array $delivery = null,
		string $stage = 'scope',
		string $reason = 'unknown_failure',
		?callable $details = null,
	): Result
	{
		$this->logFailure($delivery, $stage, $reason, details: $details);

		return (new Result())->addError(new Error($message, $code, ['reasonCode' => $reason]));
	}

	private function getLedgerExceptionResult(\Throwable $exception): ?DatabaseFailureResult
	{
		$result = DatabaseFailureResult::fromException(
			$exception, new Error('Could not process the Vibeoffice delivery.', 'vibeoffice_delivery_failed'),
		);

		return $result instanceof DatabaseFailureResult ? $result->atStage('ledger') : null;
	}

	private function logFailure(
		?array $delivery,
		string $stage,
		string $reason,
		?callable $errors = null,
		?callable $details = null,
		?\Throwable $exception = null,
	): void
	{
		try
		{
			if ($errors !== null)
			{
				$reason = SaveFailureDiagnostic::reasonFromErrors($errors());
			}
			($this->diagnosticLogger ?? LoggerProvider::get('disk.vibeoffice.webhook'))->log(
				$exception === null ? 'warning' : 'error',
				'vibeoffice webhook diagnostic',
				[
					'operation' => 'saved',
					'code' => $exception === null ? 'save_refused' : 'delivery_exception',
					'exception_class' => $exception !== null ? $exception::class : null,
					'event' => 'document.saved',
					'delivery_id' => $delivery['DELIVERY_ID'] ?? null,
					'document_correlation_id' => DiagnosticContext::documentCorrelationId($delivery['HOST_DOC_KEY'] ?? null),
					'stage' => $stage,
					'reason_code' => $reason,
					'result_object_id' => $delivery['RESULT_OBJECT_ID'] ?? null,
					'result_version_id' => $delivery['RESULT_VERSION_ID'] ?? null,
					'snapshot_seq' => $delivery['SNAPSHOT_SEQ'] ?? null,
					'delivery_status' => $delivery['STATUS'] ?? null,
					'delivery_outcome' => $delivery['OUTCOME'] ?? null,
					'delivery_notified' => isset($delivery['NOTIFIED']) ? (bool)$delivery['NOTIFIED'] : null,
				] + ($details !== null ? $details() : []),
			);
		}
		catch (\Throwable)
		{
			// Diagnostics must not change the saved document result.
		}
	}
}
