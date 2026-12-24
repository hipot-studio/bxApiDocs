<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignatureStatus;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignaturePolicyRepository;
use Bitrix\Disk\Document\Vibeoffice\Webhook\SignaturePolicyTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\Document\Vibeoffice\Connection\PlatformNamespace;
use Bitrix\Disk\Document\Vibeoffice\Logging\DatabaseFailureResult;
use Bitrix\Disk\Document\Vibeoffice\Logging\LoggerProvider;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internal\Service\Audit\AuditTransaction;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionException;
use Bitrix\Disk\Internal\Service\Audit\AuditTransactionOutcome;
use Bitrix\Disk\Version;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UuidGenerator;
use Bitrix\Main\Web\Json;
use Psr\Log\LoggerInterface;

class DocumentStateRepository
{
	public const SOURCE_DISCOVERY_CONNECTION_NAME = 'disk.vibeoffice.source_discovery';
	private const LOCK_TIMEOUT = 5;
	private const TERMINAL_PROOF_STORED = 'stored';
	private const TERMINAL_PROOF_DEFERRED = 'deferred';
	private const TERMINAL_PROOF_SKIPPED = 'skipped';
	public const REASON_PLACEMENT_CONFLICT = 'placement_conflict';
	public const UNATTEMPTED_SHELL_MAX_AGE = 86400;

	private const LOGGER_ID = 'disk.vibeoffice.state';
	private const OPEN_TRACE_VO_KEYS = [
		DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY,
		DocumentSessionManager::CONTEXT_VO_PARTICIPANT_OPEN_TOKENS_KEY,
		DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPT_FLOOR_KEY,
		DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY,
		'openRecovery',
		'session_id',
		'editor_key',
		'rev',
	];

	private static array $heldLocks = [];
	private static bool $lockWaitDisabled = false;
	private static array $freshDocumentTransactions = [];
	private static ?array $preLockedObjects = null;
	private static ?Connection $discoveryConnection = null;
	private static ?Connection $discoveryPrimaryConnection = null;
	private ?array $sharedAdmission = null;

	private LoggerInterface $diagnosticLogger;

	public function __construct(
		private readonly ?Configuration $configuration = null,
		?LoggerInterface $diagnosticLogger = null,
	)
	{
		$this->diagnosticLogger = $diagnosticLogger ?? LoggerProvider::get(self::LOGGER_ID);
	}

	public function getByKey(string $hostDocKey): ?array
	{
		return Models\DocumentStateTable::query()
			->setSelect(SharedEditingSchema::documentFields())
			->where('HOST_DOC_KEY', $hostDocKey)
			->fetch() ?: null
		;
	}

	/** The receipt is returned only after the transaction containing its reservation commits. */
	public function admitSharedEdit(
		array $localFields,
		array $access,
		\Closure $revalidate,
		OpeningBudget $budget,
		?string $successorHash = null,
		bool $forOpenOperation = false,
		bool $replaceUnusableSuccessor = false,
		?Open\RecoverySuccessor $recovery = null,
	): Result
	{
		$transition = new SharedEditTransition($this, forOpenOperation: $forOpenOperation);
		return $transition->withDeferredDefect($this->admitSharedEditWithTransition(
			$localFields, $access, $revalidate, $budget, $successorHash, $transition,
			$replaceUnusableSuccessor, $recovery,
		));
	}

	private function admitSharedEditWithTransition(
		array $localFields,
		array $access,
		\Closure $revalidate,
		OpeningBudget $budget,
		?string $successorHash,
		SharedEditTransition $transition,
		bool $replaceUnusableSuccessor = false,
		?Open\RecoverySuccessor $recovery = null,
	): Result
	{
		if ($budget->remainingMs() <= 0 || self::hasOpenTransaction() || self::holdsAnyLock())
		{
			return $this->sharedBusy();
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			if (self::hasOpenTransaction() || self::holdsAnyLock()
				|| !SharedEditingSchema::isReady()
				|| !is_array($localFields['fields'] ?? null)
				|| !array_key_exists('hasUploadCleanupMarker', $localFields)
				|| ($localFields['hasUploadCleanupMarker'] !== null
					&& !is_bool($localFields['hasUploadCleanupMarker'])))
			{
				return $this->sharedBusy();
			}
			$fields = $localFields['fields'];
			$objectId = (int)($fields['OBJECT_ID'] ?? 0);
			if (!$this->isValidSharedAccess($access, $objectId)
				|| (int)($fields['USER_ID'] ?? -1) !== (int)\Bitrix\Main\Engine\CurrentUser::get()->getId())
			{
				return $this->failure('Invalid editing access.', 'vibeoffice_access_denied');
			}
			if (!SharedEditingUsage::markUsed())
			{
				return $this->sharedBusy();
			}
			while ($budget->remainingMs() > 0)
			{
				$file = File::loadById($objectId);
				if (!$file || $file->isDeleted() || (int)$file->getRealObjectId() !== $objectId)
				{
					return $transition->missingFile();
				}
				$local = DocumentSession::buildFromArray($fields);
				$scope = HostDocumentKey::createScope($local, $file, 1);
				if (!$this->matchesAccessChannel($local, $access))
				{
					return $this->failure('Invalid editing channel.', 'vibeoffice_access_denied');
				}
				if (!$this->findSharedMarker($objectId))
				{
					$prepared = $transition->prepareForAdmission($objectId, $budget, $access, $revalidate);
					if (!$prepared->isSuccess())
					{
						return $prepared;
					}
					$file = File::loadById($objectId);
					if (!$file || $file->isDeleted())
					{
						return $transition->missingFile();
					}
				}
				$content = $this->liveContent($file);
				$candidate = $this->findSharedCandidate($objectId, $content);
				$generation = hash('sha256', 'shared-edit-v1:'
					. HostDocumentKey::contentGeneration($scope, $content['EXPECTED_FILE_ID'],
						$content['EXPECTED_CONTENT_VERSION']) . ':' . bin2hex(random_bytes(32)));
				$mode = ($this->configuration ?? new Configuration())->isStableDocumentKeyEnabled()
					? HostDocumentKey::MODE_STABLE : HostDocumentKey::MODE_LEGACY;
				$key = $candidate['HOST_DOC_KEY'] ?? ($mode === HostDocumentKey::MODE_STABLE
					? HostDocumentKey::create($scope, $generation) : bin2hex(random_bytes(16)));
				if ($budget->remainingMs() <= 0)
				{
					return $this->sharedBusy();
				}
				$selection = [
					'scope' => $scope, 'content' => $content, 'candidate' => $candidate,
					'generation' => $generation, 'mode' => $mode, 'key' => $key, 'successorHash' => $successorHash,
				'replaceUnusableSuccessor' => $replaceUnusableSuccessor, 'recovery' => $recovery,
				];
				$result = $this->runLocked(
					self::getDocumentLockName($key),
					fn(): Result => $this->admitSharedEditLocked(
						$localFields, $access, $revalidate, $budget, $transition, $selection,
					),
					false,
					min(self::LOCK_TIMEOUT, intdiv($budget->remainingMs(), 1000)),
					$budget->deadlineForOpen(),
				);
				$errorCodes = array_map(static fn(Error $error) => $error->getCode(), $result->getErrors());
				if (!in_array('vibeoffice_candidate_changed', $errorCodes, true))
				{
					return $budget->remainingMs() <= 0
						|| array_intersect(['vibeoffice_lock_timeout', 'vibeoffice_state_failed'], $errorCodes) !== []
						? $this->sharedBusy() : $result;
				}
			}
			return $this->sharedBusy();
		}
		catch (\Throwable $exception)
		{
			$this->logStateException($exception);
			return $this->sharedBusy();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/**
	 * The real file row serializes view-first selection with shared editing admission.
	 * @param array{sessionId: int, openId: string}|null $releasedEdit
	 */
	public function admitView(
		Open\EntryAdmission $entry, string $keyKind, OpeningBudget $budget, ?string $successorHash = null,
		bool $replaceUnusableSuccessor = false, ?array $releasedEdit = null,
	): Result
	{
		if ($budget->remainingMs() < 1100 || self::hasOpenTransaction() || self::holdsAnyLock()
			|| !SharedEditingSchema::isReady() || !in_array($keyKind, ['edit', 'overflow'], true)
			|| !SharedEditingUsage::markUsed())
		{
			return $this->sharedBusy();
		}
		$id = (int)$entry->file->getRealObjectId();
		$transition = new SharedEditTransition($this, forOpenOperation: true);
		$afterReadiness = false;
		$admit = function () use (
			$id, $entry, $keyKind, $budget, $successorHash, $replaceUnusableSuccessor, $transition,
			$releasedEdit, &$afterReadiness,
		): Result {
			$file = $this->loadLockedFile($id);
			$fresh = $entry->refresh(readOnly: $afterReadiness);
			$identity = $fresh?->viewFingerprint();
			if (!$file || $identity === null || $identity !== $entry->viewFingerprint()
				|| ($file->isDeleted() && !$fresh->isUnifiedObjectView()))
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			}
			$shared = $fresh->version === null && $keyKind === 'edit';
			if ($shared && ($afterReadiness || !$this->findSharedMarker($id, true)))
			{
				$settled = $transition->verifyLocked($file, $budget, $fresh);
				if (!$settled->isSuccess())
				{
					return $settled;
				}
			}
			$kind = $fresh->version === null ? $keyKind : 'version';
			$existing = $this->findOpenSuccessor($id, $successorHash);
			$sharedState = null;
			if ($releasedEdit !== null && $successorHash !== null && $kind !== 'version'
				&& ($existing === null || !$this->isCurrentGeneration($existing, $file)))
			{
				$content = $this->liveContent($file);
				$successorHash = hash('sha256', implode('|', [
					$successorHash,
					$content['EXPECTED_FILE_ID'],
					$content['EXPECTED_CONTENT_VERSION'],
					$this->getPlatformNamespace()->current(),
				]));
				$existing = $this->findOpenSuccessor($id, $successorHash);
				if ($shared && ($existing === null || !$this->isCurrentGeneration($existing, $file)))
				{
					$sharedState = $this->findSharedCandidate($id, $content, true);
					if ($sharedState === null)
					{
						$result = $this->createViewState([
							'OBJECT_ID' => $id,
							'VERSION_ID' => 0,
							'SESSION_TYPE' => DocumentSession::TYPE_EDIT,
							'EXTERNAL_LINK_ID' => 0,
							'EDIT_SCOPE_VERSION' => 1,
						], $content, $kind);
						if (!$result->isSuccess())
						{
							return $result;
						}
						$sharedState = $result->getData()['state'];
					}
					// A room can be retired without changing the saved bytes.
					$successorHash = hash('sha256', $successorHash . '|' . $sharedState['HOST_DOC_KEY']);
					$existing = $this->findOpenSuccessor($id, $successorHash);
				}
			}
			if ($existing !== null)
			{
				if ($existing->isView() && $fresh->matches($existing)
					&& (DocumentSessionManager::extractVoMetadata($existing)['viewKey'] ?? null) === $kind)
				{
					return $this->completeViewAdmission(
						(new Result())->setData(['session' => $existing]), $fresh, $releasedEdit, $budget,
					);
				}
				if (!$replaceUnusableSuccessor || $budget->remainingMs() <= 0)
				{
					return $this->sharedBusy();
				}
			}
			$session = $fresh->viewManager()->createViewCarrier(
				$kind, $identity, $existing === null ? $successorHash : null,
			);
			if (!$session)
			{
				return $this->sharedBusy();
			}
			$scope = HostDocumentKey::createScope($session, $file, (int)$shared);
			if (!$shared)
			{
				$scope['EXTERNAL_LINK_ID'] = 0;
			}
			$content = $this->readContent($session, $file);
			if (!$content)
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_source_not_found');
			}
			$state = $shared ? ($sharedState ?? $this->findSharedCandidate($id, $content, true)) : null;
			if (!$state)
			{
				$result = $this->createViewState($scope, $content, $kind);
				if (!$result->isSuccess())
				{
					return $result;
				}
				$state = $result->getData()['state'];
			}
			if (!$state || !$this->matchesScope($state, $scope) || !$this->matchesContent($state, $content)
				|| (int)$state['CONFLICTED'] !== 0 || !$this->isViewNamespaceCurrent($state)
				|| ($shared && !HostDocumentKey::matchesSharedEditScope($state, $state['HOST_DOC_KEY'])))
			{
				return $this->sharedBusy();
			}
			$metadata = [
				HostDocumentKey::CONTEXT_KEY => $state['HOST_DOC_KEY'],
				DocumentSessionManager::CONTEXT_VO_CONTENT_VERSION_KEY => $content['EXPECTED_CONTENT_VERSION'],
				'contentFileId' => $content['EXPECTED_FILE_ID'],
			];
			if (!(new DocumentSessionManager())->mergeVoMetadataLocked(
				$session, static fn(array $vo): array => array_merge($vo, $metadata),
			) || $budget->remainingMs() <= 0)
			{
				return $this->sharedBusy();
			}
			return $this->completeViewAdmission(
				$this->boundResult(DocumentSession::loadById((int)$session->getId()), $state),
				$fresh, $releasedEdit, $budget,
			);
		};
		$admitLocked = fn(): Result => $this->runLocked('disk_vo_view_' . $id, $admit,
			timeout: min(self::LOCK_TIMEOUT, intdiv($budget->remainingMs(), 1000)), deadline: $budget->deadlineForOpen());
		$result = $admitLocked();
		if ($result->getData()['viewReadinessRequired'] ?? false)
		{
			// The previous transaction and view mutex have ended. Readers may only inspect the old room.
			$revalidate = function (File $file) use ($entry): Result {
				$fresh = $entry->refresh(readOnly: true);
				return $fresh !== null && (int)$fresh->file->getRealObjectId() === (int)$file->getId()
					&& ($identity = $fresh->viewFingerprint()) !== null && $identity === $entry->viewFingerprint()
					? new Result() : $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			};
			$result = $transition->prepareForView($id, $budget, $revalidate);
			if ($result->isSuccess())
			{
				$afterReadiness = true;
				$result = $budget->remainingMs() >= 1100 ? $admitLocked() : $this->sharedBusy();
			}
		}
		return $transition->withDeferredDefect($result);
	}

	/** @param array{sessionId: int, openId: string} $releasedEdit */
	public function keepDisplayedView(
		Open\EntryAdmission $entry, DocumentSession $displayed, array $releasedEdit, OpeningBudget $budget,
	): Result
	{
		if ($budget->remainingMs() < 1100 || self::hasOpenTransaction() || self::holdsAnyLock())
		{
			return $this->sharedBusy();
		}
		$id = (int)$entry->file->getRealObjectId();

		$keep = function () use ($id, $entry, $displayed, $releasedEdit, $budget): Result {
			$file = $this->loadLockedFile($id);
			$fresh = $entry->refresh(readOnly: true);
			if (!$file || !$fresh || !$fresh->canKeepDisplayedView($displayed))
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			}

			return $this->completeViewAdmission(new Result(), $fresh, $releasedEdit, $budget);
		};

		return $this->runLocked('disk_vo_view_' . $id, $keep,
			timeout: min(self::LOCK_TIMEOUT, intdiv($budget->remainingMs(), 1000)), deadline: $budget->deadlineForOpen());
	}

	private function createViewState(array $scope, array $content, string $kind): Result
	{
		$generation = HostDocumentKey::contentGeneration(
			$scope, $content['EXPECTED_FILE_ID'], $content['EXPECTED_CONTENT_VERSION'],
		);
		$mode = HostDocumentKey::MODE_STABLE;
		$namespace = $this->getPlatformNamespace()->current() ?? '';
		if (($scope['EDIT_SCOPE_VERSION'] ?? 0) === 1)
		{
			$generation = hash('sha256', $generation . ':' . bin2hex(random_bytes(32)));
			$mode = ($this->configuration ?? new Configuration())->isStableDocumentKeyEnabled()
				? HostDocumentKey::MODE_STABLE : HostDocumentKey::MODE_LEGACY;
			$key = $mode === HostDocumentKey::MODE_STABLE
				? HostDocumentKey::create($scope, $generation) : bin2hex(random_bytes(16));
		}
		else
		{
			$key = HostDocumentKey::createIsolatedView($scope, $generation, $kind, $namespace);
		}
		$state = $this->findStateForUpdate($key);
		if (!$state)
		{
			$added = Models\DocumentStateTable::add($scope + $content + [
				'HOST_DOC_KEY' => $key, 'KEY_MODE' => $mode, 'CONTENT_GENERATION' => $generation,
				'NAMESPACE' => $namespace,
			]);
			if (!$added->isSuccess())
			{
				return (new Result())->addErrors($added->getErrors());
			}
			$state = $this->findStateForUpdate($key);
		}

		return $state ? (new Result())->setData(['state' => $state]) : $this->sharedBusy();
	}

	/** @param array{sessionId: int, openId: string}|null $releasedEdit */
	private function completeViewAdmission(
		Result $admission, Open\EntryAdmission $entry, ?array $releasedEdit, OpeningBudget $budget,
	): Result
	{
		if ($budget->remainingMs() <= 0)
		{
			return $this->sharedBusy();
		}
		if ($releasedEdit !== null && !$this->releaseClosedEditOwner($entry, $releasedEdit))
		{
			return $this->sharedBusy();
		}

		return $budget->remainingMs() > 0 ? $admission : $this->sharedBusy();
	}

	/** @param array{sessionId: int, openId: string} $releasedEdit */
	private function releaseClosedEditOwner(Open\EntryAdmission $entry, array $releasedEdit): bool
	{
		$row = self::fetchForUpdate(DocumentSessionTable::query()->setSelect(['*'])->where('ID', $releasedEdit['sessionId'])
			->where('OBJECT_ID', $entry->file->getRealObjectId())->where('SERVICE', DocumentService::Vibeoffice->value));
		if (!$row)
		{
			return true;
		}
		$session = DocumentSession::buildFromArray($row);
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$openId = $releasedEdit['openId'];
		$attempt = OpenAttemptState::readMap($vo)[$openId] ?? null;
		if (($attempt['candidate'] ?? null) !== OpenAttemptState::CANDIDATE_CLOSED
			|| !Open\RecoverySuccessor::isReplacement($session->getExternalHash())
			|| !$entry->matchesReleasedEditingSource($session) || $this->findLastOpen($openId)
			|| !OpenAttemptState::canReplayClearedTerminal($vo, $openId))
		{
			return true;
		}

		return $this->consumeClearedTerminal($session, $openId, Open\OpenReason::UnclassifiedRefusal);
	}

	private function admitSharedEditLocked(
		array $localFields,
		array $access,
		\Closure $revalidate,
		OpeningBudget $budget,
		SharedEditTransition $transition,
		array $selection,
	): Result
	{
		['scope' => $scope, 'content' => $content, 'candidate' => $candidate,
			'generation' => $generation, 'mode' => $mode, 'key' => $key] = $selection;
		$objectId = $scope['OBJECT_ID'];
		$fields = $localFields['fields'];
		// The SQL scope bounds native waits to one second; the mutex may have spent that remainder.
		if ($budget->remainingMs() < 1100)
		{
			return $this->sharedBusy();
		}
		$file = $this->loadLockedFile($objectId);
		if (!$file || $file->isDeleted() || (int)$file->getRealObjectId() !== $objectId)
		{
			return $transition->missingFile();
		}
		if ($budget->remainingMs() <= 0)
		{
			return $this->sharedBusy();
		}
		$verified = $revalidate($file);
		if (!$verified->isSuccess())
		{
			return $verified;
		}
		$freshAccess = $verified->getData();
		if (!$this->isValidSharedAccess($freshAccess, $objectId)
			|| !$this->sameAccessVisitor($access, $freshAccess))
		{
			return $this->failure('The editing source changed.', 'vibeoffice_access_denied');
		}
		$currentContent = $this->liveContent($file);
		$current = $this->findSharedCandidate($objectId, $currentContent, true);
		if ($currentContent !== $content
			|| ($current['HOST_DOC_KEY'] ?? null) !== ($candidate['HOST_DOC_KEY'] ?? null))
		{
			return $this->failure('The editing candidate changed.', 'vibeoffice_candidate_changed');
		}
		$marker = $this->findSharedMarker($objectId, true);
		if (!$marker)
		{
			$settled = $transition->verifyLocked($file, $budget);
			if (!$settled->isSuccess())
			{
				return $budget->remainingMs() <= 0 ? $this->sharedBusy() : $settled;
			}
		}
		if ($budget->remainingMs() <= 0)
		{
			return $this->sharedBusy();
		}
		$owner = (new SharedEditingAccess())->resolveOwner(
			$file, $freshAccess, isset($fields['OWNER_ID']) ? (int)$fields['OWNER_ID'] : null,
		);
		if ($owner === null)
		{
			return $this->failure('The editing owner is unavailable.', 'vibeoffice_owner_unavailable');
		}
		if ($budget->remainingMs() <= 0)
		{
			return $this->sharedBusy();
		}
		if (!$current)
		{
			$added = Models\DocumentStateTable::add($scope + $content + [
				'HOST_DOC_KEY' => $key, 'KEY_MODE' => $mode, 'CONTENT_GENERATION' => $generation,
				'EDIT_FENCE_STATE' => $marker ? 0 : 1,
				'NAMESPACE' => $this->getPlatformNamespace()->current() ?? '',
			]);
			if (!$added->isSuccess())
			{
				return (new Result())->addErrors($added->getErrors());
			}
			$current = $this->findStateForUpdate($key);
		}
		elseif (!$marker)
		{
			$updated = Models\DocumentStateTable::update($current['ID'], ['EDIT_FENCE_STATE' => 1]);
			if (!$updated->isSuccess())
			{
				return (new Result())->addErrors($updated->getErrors());
			}
			$current['EDIT_FENCE_STATE'] = 1;
		}
		$hash = $selection['successorHash'];
		$recovery = $selection['recovery'];
		$readmitSigned = $recovery !== null && !$recovery->usedReplacement;
		$terminalPredecessor = null;
		$replacement = $budget->remainingMs() > 0
			? $this->findOpenSuccessor($objectId, $recovery?->replacementHash) : null;
		if (
			$replacement !== null
			&& ($recovery->usedReplacement || (int)$replacement->getId() >= $recovery->previousSessionId)
			&& $this->matchesEditingSuccessor($replacement, (int)$fields['USER_ID'], $freshAccess)
		)
		{
			$hash = $replacement->getExternalHash();
		}
		elseif ($replacement === null && $recovery?->usedReplacement && $budget->remainingMs() > 0)
		{
			$previous = $this->findRecoveryRetryPredecessor(
				$objectId, $recovery, (int)$fields['USER_ID'], $freshAccess,
			);
			if ($previous !== null)
			{
				$vo = DocumentSessionManager::extractVoMetadata($previous);
				$openId = $recovery->previousOpenId;
				if (OpenAttemptState::readLastToken($vo) !== $openId)
				{
					return $this->sharedBusy();
				}
				$binding = $this->findLastOpen($openId);
				if ($binding && (int)$binding['ACCESS_REVOKE_STATE'] !== 0)
				{
					return $this->sharedBusy();
				}
				if (!$binding)
				{
					if (!OpenAttemptState::canReplayClearedTerminal($vo, $openId))
					{
						return $this->sharedBusy();
					}
					$terminalPredecessor = [$previous, $openId];
				}
				$hash = $recovery->replacementHash;
			}
		}
		while ($hash !== null && $budget->remainingMs() > 0)
		{
			$existing = $replacement?->getExternalHash() === $hash
				? $replacement : $this->findOpenSuccessor($objectId, $hash);
			$legacyRetry = false;
			if ($existing === null && $readmitSigned
				&& ($legacyHash = Open\RecoverySuccessor::legacyHash($hash)) !== null)
			{
				$existing = $this->findOpenSuccessor($objectId, $legacyHash);
				if ($existing !== null)
				{
					$hash = $legacyHash;
					$legacyRetry = true;
				}
			}
			if ($existing === null)
			{
				break;
			}
			if ($this->matchesEditingSuccessor($existing, (int)$fields['USER_ID'], $freshAccess))
			{
				$vo = DocumentSessionManager::extractVoMetadata($existing);
				$lastToken = OpenAttemptState::readLastToken($vo);
				$lastOpen = $this->findLastOpen($lastToken);
				$terminal = !$lastOpen && $lastToken !== null
					&& OpenAttemptState::canReplayClearedTerminal($vo, $lastToken);
				$isReplacement = Open\RecoverySuccessor::isReplacement($hash);
				if ($isReplacement && !$lastOpen)
				{
					$stored = $vo[DocumentSessionManager::CONTEXT_VO_REPLACEMENT_REFUSAL_KEY][$lastToken] ?? null;
					$reason = is_string($stored) ? Open\OpenReason::tryFrom($stored) : null;
					$reason ??= $terminal ? Open\OpenReason::UnclassifiedRefusal : null;
					if ($lastToken === null || $reason === null || $budget->remainingMs() <= 0)
					{
						return $this->sharedBusy();
					}

					return (new Result())->setData(['releasedReplacement' => new Open\ReplacementAdmission(
						$existing, ['openId' => $lastToken, 'reason' => $reason],
					)]);
				}
				if (!$lastOpen && $readmitSigned && ($legacyRetry || $recovery->matchesRetry($existing)))
				{
					if (!$terminal)
					{
						return $this->sharedBusy();
					}
					$terminalPredecessor = [$existing, $lastToken];
					$hash = $recovery->replacementHash;

					continue;
				}
				$matchesKey = HostDocumentKey::resolve($existing) === $key;
				if (($matchesKey || $isReplacement) && $this->hasClosedLastOpen($lastOpen))
				{
					// An older signed wait must follow the same reservation as the token this refusal issued.
					$hash = $readmitSigned && !$isReplacement && $lastToken !== null
						? $recovery->retryAfter($lastToken)
						: Open\RecoverySuccessor::next($hash, (int)$existing->getId(), $recovery !== null);

					continue;
				}
				if (!$matchesKey && $recovery !== null && $lastToken !== null
					&& $lastOpen && (int)$lastOpen['ACCESS_REVOKE_STATE'] === 0)
				{
					$previousState = $this->findStateForUpdate(HostDocumentKey::resolve($existing));
					if ($previousState !== null && $this->matchesSharedEditingSource($previousState, $existing, $file)
						&& ((int)$previousState['EDIT_FENCE_STATE'] === 2
							|| !$this->matchesContent($previousState, $currentContent)))
					{
						if ($readmitSigned && $lastOpen['STATUS'] === Models\PlatformSessionTable::STATUS_REFUSED)
						{
							$hash = $recovery->retryAfter($lastToken);

							continue;
						}
						if ($isReplacement && $existing->isActive())
						{
							// The old reservation and any outstanding sends stay with their original room.
							$hash = Open\RecoverySuccessor::next($hash, (int)$existing->getId(), signed: true);

							continue;
						}
					}
				}
				if ($matchesKey && $existing->isActive())
				{
					if ($legacyRetry && !$this->rememberLegacyRecoveryRetry($existing, $vo, $recovery))
					{
						return $this->sharedBusy();
					}

					return $budget->remainingMs() > 0 ? $this->boundResult($existing, $current) : $this->sharedBusy();
				}
			}
			if (!$selection['replaceUnusableSuccessor'])
			{
				return $this->sharedBusy();
			}
			$hash = null;
		}
		if ($budget->remainingMs() <= 0)
		{
			return $this->sharedBusy();
		}
		$result = $this->reserveSharedSession($localFields, $current, $freshAccess, $owner, $hash);
		if ($result->isSuccess() && $terminalPredecessor !== null
			&& !$this->consumeClearedTerminal(...$terminalPredecessor))
		{
			return $this->sharedBusy();
		}

		return $budget->remainingMs() > 0 && $this->isValidSharedAccess($freshAccess, $objectId)
			? $result : $this->sharedBusy();
	}

	private function matchesEditingSuccessor(DocumentSession $session, int $userId, array $access): bool
	{
		return $session->isEdit() && $session->belongsToUser($userId)
			&& $this->matchesAccessChannel($session, $access);
	}

	private function findRecoveryRetryPredecessor(
		int $objectId, Open\RecoverySuccessor $recovery, int $userId, array $access,
	): ?DocumentSession
	{
		$row = self::fetchForUpdate(DocumentSessionTable::query()->setSelect(['*'])
			->where('ID', $recovery->previousSessionId)->where('OBJECT_ID', $objectId)
			->where('SERVICE', DocumentService::Vibeoffice->value));
		if (!$row)
		{
			return null;
		}
		$session = DocumentSession::buildFromArray($row);

		return $this->matchesEditingSuccessor($session, $userId, $access) && $recovery->matchesRetry($session)
			? $session : null;
	}

	private function consumeClearedTerminal(
		DocumentSession $session, string $openId, ?Open\OpenReason $reason = null,
	): bool
	{
		return (new DocumentSessionManager())->mergeVoMetadataLocked(
			$session,
			static function (array $vo) use ($openId, $reason): ?array {
				if (!OpenAttemptState::canReplayClearedTerminal($vo, $openId))
				{
					return null;
				}
				$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY][$openId]['consumed'] = true;
				if ($reason !== null)
				{
					$vo[DocumentSessionManager::CONTEXT_VO_REPLACEMENT_REFUSAL_KEY] = [$openId => $reason->value];
				}

				return $vo;
			},
		);
	}

	/** Keep the signed lineage without changing the address of an already issued session. */
	private function rememberLegacyRecoveryRetry(
		DocumentSession $session, array $vo, Open\RecoverySuccessor $recovery,
	): bool
	{
		$key = Open\RecoverySuccessor::LEGACY_REPLACEMENT_CONTEXT_KEY;
		$stored = $vo[$key] ?? null;
		return $stored === $recovery->replacementHash || ($stored === null
			&& (new DocumentSessionManager())->mergeVoMetadataLocked(
				$session, static fn(array $metadata): array => $metadata + [$key => $recovery->replacementHash],
			));
	}

	/** A refused or revoked last reservation, such as one held by a save recovery, cannot be opened again. */
	private function hasClosedLastOpen(array|false $row): bool
	{
		return $row && ((int)$row['ACCESS_REVOKE_STATE'] !== 0 || !in_array($row['STATUS'], [
			Models\PlatformSessionTable::STATUS_PENDING, Models\PlatformSessionTable::STATUS_ACTIVE,
		], true));
	}

	private function findLastOpen(?string $token): array|false
	{
		return $token === null ? false : Models\PlatformSessionTable::query()
			->setSelect(['STATUS', 'ACCESS_REVOKE_STATE'])->where('OPEN_TOKEN', $token)->fetch()
		;
	}

	/** Both admission paths hold the real file row until their successor is committed. */
	private function findOpenSuccessor(int $objectId, ?string $hash): ?DocumentSession
	{
		if ($hash === null)
		{
			return null;
		}
		$row = self::fetchForUpdate(DocumentSessionTable::query()->setSelect(['*'])
			->where('OBJECT_ID', $objectId)->where('SERVICE', DocumentService::Vibeoffice->value)->where('EXTERNAL_HASH', $hash));
		return $row ? DocumentSession::buildFromArray($row) : null;
	}

	private function reserveSharedSession(array $localFields, array $state, array $access, int $owner, ?string $hash): Result
	{
		$fields = $localFields['fields'];
		$key = $state['HOST_DOC_KEY'];
		$objectId = (int)$state['OBJECT_ID'];
		$content = [
			'EXPECTED_FILE_ID' => (int)$state['EXPECTED_FILE_ID'],
			'EXPECTED_CONTENT_VERSION' => (int)$state['EXPECTED_CONTENT_VERSION'],
		];
		$context = Json::decode($fields['CONTEXT']);
		unset($context[DocumentSessionManager::CONTEXT_VO_KEY]);
		$fields['CONTEXT'] = Json::encode($context);
		$fields['OWNER_ID'] = $owner;
		$fields['EXTERNAL_HASH'] = $hash ?? bin2hex(random_bytes(16));
		unset($fields['ID']);
		$errors = new \Bitrix\Disk\Internals\Error\ErrorCollection();
		$session = DocumentSession::add($fields, $errors, $localFields['hasUploadCleanupMarker']);
		if (!$session)
		{
			return $this->failure('Could not create an editing channel.', 'vibeoffice_session_failed');
		}
		self::fetchForUpdate(DocumentSessionTable::query()->setSelect(['ID'])->where('ID', $session->getId()));
		$metadata = [
			HostDocumentKey::CONTEXT_KEY => $key,
			DocumentSessionManager::CONTEXT_VO_CONTENT_VERSION_KEY => $content['EXPECTED_CONTENT_VERSION'],
			'contentFileId' => $content['EXPECTED_FILE_ID'],
			DocumentSessionManager::CONTEXT_VO_SAVED_VERSION_ID_KEY =>
				DocumentSessionManager::getLatestSavedVersionId($objectId),
		];
		if (!(new DocumentSessionManager())->mergeVoMetadataLocked(
			$session, static fn(array $vo): array => array_merge($vo, $metadata),
		))
		{
			return $this->sharedBusy();
		}
		$session = DocumentSession::loadById((int)$session->getId());
		$this->sharedAdmission = ['key' => $key, 'access' => $access];
		try
		{
			$reserved = (new SessionRegistry($this))->reserveSharedOpenLocked($session, $state, $access);
		}
		finally
		{
			$this->sharedAdmission = null;
		}
		if (!$reserved->isSuccess())
		{
			return $reserved;
		}
		return (new Result())->setData($reserved->getData() + [
			'session' => DocumentSession::loadById((int)$session->getId()),
			'state' => $state, 'access' => $access,
		]);
	}

	/** Only the repository currently creating the durable receipt can reserve its shared token. */
	public function isSharedAdmissionLocked(string $key, array $access): bool
	{
		return $this->sharedAdmission === ['key' => $key, 'access' => $access]
			&& self::hasOpenTransaction() && self::isDocumentLocked($key);
	}

	public function hasSharedEditMarker(int $objectId): bool
	{
		return $this->findSharedMarker($objectId, self::hasOpenTransaction()) !== null;
	}

	private function findSharedMarker(int $objectId, bool $locked = false): ?array
	{
		if (array_diff(['EDIT_SCOPE_VERSION', 'EDIT_FENCE_STATE'], SharedEditingSchema::documentFields()) !== [])
		{
			return null;
		}
		$query = Models\DocumentStateTable::query()->setSelect(['ID'])
			->where('OBJECT_ID', $objectId)->where('EDIT_SCOPE_VERSION', 1)
			->where('SESSION_TYPE', DocumentSession::TYPE_EDIT)->where('VERSION_ID', 0)
			->whereIn('EDIT_FENCE_STATE', [1, 2])->setLimit(1);
		return $locked ? self::fetchForUpdate($query) : ($query->fetch() ?: null);
	}

	public function hasActiveViewGrant(DocumentSession $view): bool
	{
		$token = OpenAttemptState::readLastToken(DocumentSessionManager::extractVoMetadata($view));
		$row = $token ? Models\PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('OPEN_TOKEN', $token)->where('STATUS', Models\PlatformSessionTable::STATUS_ACTIVE)->fetch() : null;
		return $row && SharedSessionScope::matchesViewBinding($view, $row) && Open\EntryAdmission::canRetainView($view, $row);
	}

	public function editAvailabilityKeyForView(DocumentSession $view, File $file): ?string
	{
		$objectId = (int)$file->getId();
		if (!$view->isView() || $view->isVersion() || (int)$view->getObjectId() !== $objectId || $file->isDeleted())
		{
			return null;
		}
		$row = $this->findSharedCandidate($objectId, $this->liveContent($file));
		if ($row === null)
		{
			// The platform treats an unknown key as eligible for a new opening attempt.
			// This key is used only for the check and cannot reserve the next edit room.
			return 'vo1_' . hash('sha256', 'disk-edit-availability-v1:' . $objectId);
		}
		return $this->isViewNamespaceCurrent($row) && HostDocumentKey::matchesSharedEditScope($row, $row['HOST_DOC_KEY'])
			? $row['HOST_DOC_KEY'] : null;
	}

	private function findSharedCandidate(int $objectId, array $content, bool $locked = false): ?array
	{
		$query = Models\DocumentStateTable::query()->setSelect(SharedEditingSchema::documentFields())
			->where('OBJECT_ID', $objectId)->where('EDIT_SCOPE_VERSION', 1)
			->where('SESSION_TYPE', DocumentSession::TYPE_EDIT)->where('VERSION_ID', 0)
			->where('EXTERNAL_LINK_ID', 0)->where('CONFLICTED', 0)->whereIn('EDIT_FENCE_STATE', [0, 1])
			->setOrder(['ID' => 'DESC'])->setLimit(1);
		$namespaces = $this->getPlatformNamespace()->documentValues();
		if ($namespaces !== null)
		{
			$query->whereIn('NAMESPACE', $namespaces);
		}
		foreach ($content as $field => $value)
		{
			$query->where($field, $value);
		}
		$state = $locked ? self::fetchForUpdate($query) : ($query->fetch() ?: null);
		return $state && $this->matchesContent($state, $content) ? $state : null;
	}

	private function isValidSharedAccess(array $access, int $objectId): bool
	{
		$context = $access['context'] ?? null;
		$source = $access['sourceType'] ?? null;
		$id = $access['sourceId'] ?? null;
		if (!is_array($context) || $objectId <= 0 || ($context['schemaVersion'] ?? null) !== 1
			|| array_diff(array_keys($context), [
				'schemaVersion', 'objectId', 'sourceType', 'sourceId', 'attachedObjectId',
				'versionId', 'visitorFingerprint', 'confirmationFingerprints',
			]) !== []
			|| ($context['objectId'] ?? null) !== $objectId || ($context['sourceType'] ?? null) !== $source
			|| ($context['sourceId'] ?? null) !== $id || !is_int($id)
			|| !in_array($source, ['internal', 'attached', 'external', 'unified'], true)
			|| !array_key_exists('actorUserId', $access)
			|| ($access['actorUserId'] !== null && (!is_int($access['actorUserId']) || $access['actorUserId'] <= 0))
			|| !array_key_exists('versionId', $context) || $context['versionId'] !== null
			|| !array_key_exists('attachedObjectId', $context)
			|| ($context['attachedObjectId'] !== null
				&& (!is_int($context['attachedObjectId']) || $context['attachedObjectId'] <= 0))
			|| !is_string($context['visitorFingerprint'] ?? null)
			|| preg_match('/^[a-f0-9]{64}$/D', $context['visitorFingerprint']) !== 1
			|| !is_array($context['confirmationFingerprints'] ?? null)
			|| !is_string($access['contextHash'] ?? null)
			|| !hash_equals(hash('sha256', Json::encode($context)), $access['contextHash'])
			|| !array_key_exists('expiresAt', $access)
			|| ($access['expiresAt'] !== null && (!$access['expiresAt'] instanceof DateTime
				|| $access['expiresAt']->getTimestamp() <= time())))
		{
			return false;
		}
		foreach ($context['confirmationFingerprints'] as $fingerprint)
		{
			if (!is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1)
			{
				return false;
			}
		}
		return match ($source)
		{
			'internal' => $id === 0 && $context['attachedObjectId'] === null,
			'attached' => $id > 0 && $context['attachedObjectId'] === $id,
			default => $id > 0,
		};
	}

	private function sameAccessVisitor(array $before, array $after): bool
	{
		foreach (['actorUserId', 'sourceType', 'sourceId'] as $field)
		{
			if ($before[$field] !== $after[$field])
			{
				return false;
			}
		}
		foreach (['objectId', 'attachedObjectId', 'versionId', 'visitorFingerprint'] as $field)
		{
			if ($before['context'][$field] !== $after['context'][$field])
			{
				return false;
			}
		}
		return true;
	}

	private function matchesAccessChannel(DocumentSession $session, array $access): bool
	{
		return (int)$session->getExternalLinkId() ===
			(in_array($access['sourceType'], ['external', 'unified'], true) ? $access['sourceId'] : 0)
			&& $session->getContext()?->getAttachedObjectId() === $access['context']['attachedObjectId'];
	}

	private function sharedBusy(): Result
	{
		return $this->failure('Shared editing admission must be retried.', SessionRegistry::ERROR_CODE_BUSY);
	}

	public function isInCurrentNamespace(array $state): bool
	{
		return $this->getPlatformNamespace()->isCurrent((string)$state['NAMESPACE']);
	}

	public function currentNamespaceValues(): ?array
	{
		return $this->getPlatformNamespace()->documentValues();
	}

	public function matchesDeliveryNamespace(array $state, array $delivery): bool
	{
		return in_array(
			$delivery['NAMESPACE'],
			$this->getPlatformNamespace()->equivalentValues($state['NAMESPACE']),
			true,
		);
	}

	public function isDeliveryCoveredBySaveRecoveryCopy(array $state, array $delivery, ?array $copyRecord): bool
	{
		return in_array((int)$delivery['DELIVERY_ID'], $copyRecord['refusedForcesaveIds'] ?? [], true)
			&& $delivery['HOST_DOC_KEY'] === $state['HOST_DOC_KEY']
			&& $this->matchesDeliveryNamespace($state, $delivery);
	}

	public function hasEditStateInCurrentNamespace(int $objectId): bool
	{
		$namespaces = $this->getPlatformNamespace()->documentValues();
		if ($namespaces === null)
		{
			return false;
		}

		$query = Models\DocumentStateTable::query()
			->setSelect(['ID'])
			->where('OBJECT_ID', $objectId)
			->where('VERSION_ID', 0)
			->where('SESSION_TYPE', DocumentSession::TYPE_EDIT)
			->whereIn('NAMESPACE', $namespaces)
			->setLimit(1)
		;

		return self::fetchForUpdate($query) !== null;
	}

	private function getPlatformNamespace(): PlatformNamespace
	{
		return new PlatformNamespace(
			$this->configuration ?? ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration'),
		);
	}

	public function getSnapshot(string $hostDocKey, int $snapshotSeq): ?array
	{
		return Models\SavedSnapshotTable::query()
			->setSelect(['*'])
			->where('HOST_DOC_KEY', $hostDocKey)
			->where('SNAPSHOT_SEQ', $snapshotSeq)
			->fetch() ?: null
		;
	}

	/** The caller owns the document and file transaction and has checked the exact delivery. */
	public function storeSaveRecoveryCopy(
		array $state,
		File $original,
		SaveRecoveryReference $reference,
		array $staged,
		int $owner,
		array $refusedForcesaveIds = [],
		CopyReason $reason = CopyReason::Undelivered,
	): Result
	{
		if (!self::isDocumentLocked($state['HOST_DOC_KEY']) || !self::hasOpenTransaction()
			|| (int)$original->getId() !== (int)$state['OBJECT_ID'])
		{
			return $this->saveRecoveryMismatch();
		}
		$saved = (new ConflictCopyService())->save(
			ConflictCopyService::getNameForOriginal($original), $original->getExtension(), $staged['file'], $owner, null,
			originalObjectId: (int)$original->getId(),
		);
		if (!$saved->isSuccess())
		{
			return $saved;
		}
		$copy = $saved->getData()['file'];
		$fileId = (int)$staged['file']['ID'];
		$receipt = SaveRecoveryReference::readCopyReceipt($reference->toArray() + [
			'original_object_id' => (int)$original->getId(),
			'object_id' => (int)$copy->getId(),
			'content_version' => (int)$copy->getGlobalContentVersion(),
			'version_id' => $saved->getData()['versionId'],
			'content_sha256' => $staged['sha256'],
		]);
		if ($receipt === null || (int)$copy->getFileId() !== $fileId)
		{
			return $this->saveRecoveryMismatch();
		}
		$record = [
			'kind' => SaveRecoveryReference::COPY_RECORD_KIND,
			'generation' => $state['CONTENT_GENERATION'],
			'namespace' => $state['NAMESPACE'],
			'fileId' => $fileId,
			'ownerId' => $owner,
			'copyReason' => $reason->value,
			'receipt' => $receipt,
		];
		if ($refusedForcesaveIds !== [])
		{
			$record['refusedForcesaveIds'] = $refusedForcesaveIds;
		}
		$updated = Models\DocumentStateTable::update((int)$state['ID'], [
			'TERMINAL_PROOF' => Json::encode($record),
			'UPDATED_TIME' => new DateTime(),
		]);

		return $updated->isSuccess() ? (new Result())->setData($record) : $updated;
	}

	public function hasSaveRecoveryCopy(array $record): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$copy = File::loadById($record['receipt']['object_id']);

			return $copy && !$copy->isDeleted() && (int)$copy->getCreatedBy() === $record['ownerId']
				&& (int)$copy->getFileId() === $record['fileId']
				&& (int)$copy->getGlobalContentVersion() === $record['receipt']['content_version']
				&& (bool)\CFile::GetList([], ['ID' => $record['fileId']])->Fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** Called after the platform confirms the exact receipt. */
	public function retireAfterSaveRecoveryCopy(
		string $key,
		array $record,
		float $deadline,
		callable $validateAccess,
	): Result
	{
		return $this->withLockedDocument(
			$key,
			function (array $state, ?File $file) use ($key, $record, $validateAccess): Result {
				$reference = SaveRecoveryReference::fromArray($record['receipt']);
				if (!$file || $file->isDeleted() || !HostDocumentKey::matchesSharedEditScope($state, $key)
					|| !$this->isInCurrentNamespace($state) || $reference === null
					|| SaveRecoveryReference::readCopyRecord($state) !== $record
					|| !$this->hasSaveRecoveryCopy($record)
					|| !$this->matchesTerminalPlacement($state, $reference->placement())
					|| $this->hasTerminalDebt($state, $reference->deliveryId, $reference->placement()))
				{
					return $this->saveRecoveryMismatch();
				}
				$access = $validateAccess();
				if (!$access->isSuccess() || (int)$state['EDIT_FENCE_STATE'] === 2)
				{
					return $access;
				}

				$updated = Models\DocumentStateTable::update((int)$state['ID'], [
					'EDIT_FENCE_STATE' => 2,
					'UPDATED_TIME' => new DateTime(),
				]);

				return $this->completeSaveRecoveryRetirement($updated, (int)$state['ID'], true);
			},
			lockObject: true,
			deadline: $deadline,
		);
	}

	public function checkRetainedSaveRetirement(
		array $expected,
		float $deadline,
		callable $validateAccess,
		?array $copyRecord = null,
	): Result
	{
		return $this->withLockedDocument(
			$expected['HOST_DOC_KEY'],
			function (array $state, ?File $file) use ($expected, $validateAccess, $copyRecord): Result {
				if (!$this->matchesRetainedSaveGeneration($expected, $state, $file)
					|| SaveRecoveryReference::readCopyRecord($state) !== $copyRecord)
				{
					return $this->saveRecoveryMismatch();
				}
				$access = $validateAccess($state, $file);
				if (!$access->isSuccess())
				{
					return $access;
				}

				return (new Result())->setData([
					'content' => $this->liveContent($file),
					'retired' => (int)$state['EDIT_FENCE_STATE'] === 2,
				]);
			},
			lockObject: true,
			deadline: $deadline,
		);
	}

	/** Called only with a checked retirement receipt for this generation's platform key. */
	public function retireAfterRetainedSave(
		array $expected,
		array $originalContent,
		float $deadline,
		callable $validateAccess,
		?array $copyRecord = null,
		bool $preserveCopy = false,
	): Result
	{
		return $this->withLockedDocument(
			$expected['HOST_DOC_KEY'],
			function (array $state, ?File $file) use (
				$expected, $originalContent, $validateAccess, $copyRecord, $preserveCopy,
			): Result {
				if (!$this->matchesRetainedSaveGeneration($expected, $state, $file)
					|| ((int)$state['EDIT_FENCE_STATE'] !== 2 && $this->liveContent($file) !== $originalContent)
					|| SaveRecoveryReference::readCopyRecord($state) !== $copyRecord
					|| ($preserveCopy && ($copyRecord === null || !$this->hasSaveRecoveryCopy($copyRecord))))
				{
					return $this->saveRecoveryMismatch();
				}
				$access = $validateAccess($state, $file);
				if (!$access->isSuccess())
				{
					return $access;
				}
				if ((int)$state['EDIT_FENCE_STATE'] === 2)
				{
					return (new Result())->setData(['retired' => false]);
				}

				$updated = Models\DocumentStateTable::update((int)$state['ID'], [
					'EDIT_FENCE_STATE' => 2,
					'TERMINAL_PROOF' => $preserveCopy ? $state['TERMINAL_PROOF'] : null,
					'UPDATED_TIME' => new DateTime(),
				]);

				return $this->completeSaveRecoveryRetirement($updated, (int)$state['ID'], $preserveCopy);
			},
			lockObject: true,
			deadline: $deadline,
		);
	}

	private function completeSaveRecoveryRetirement(Result $updated, int $stateId, bool $notifyCopy): Result
	{
		if (!$updated->isSuccess())
		{
			return $updated;
		}
		if ($notifyCopy && !SaveRecoveryNotificationAgent::schedule($stateId))
		{
			return $this->failure(
				'Could not schedule recovery copy notification.', SaveRecoveryNotificationAgent::SCHEDULE_FAILED,
			);
		}

		return (new Result())->setData(['retired' => true]);
	}

	private function matchesRetainedSaveGeneration(array $expected, array $state, ?File $file): bool
	{
		return $file && !$file->isDeleted() && (int)$file->getType() === ObjectTable::TYPE_FILE
			&& (int)$file->getId() === (int)$expected['OBJECT_ID']
			&& (int)$state['OBJECT_ID'] === (int)$expected['OBJECT_ID']
			&& (int)$state['ID'] === (int)$expected['ID']
			&& $state['NAMESPACE'] === $expected['NAMESPACE']
			&& $state['CONTENT_GENERATION'] === $expected['CONTENT_GENERATION']
			&& HostDocumentKey::matchesSharedEditScope($state, $expected['HOST_DOC_KEY'])
			&& $this->isInCurrentNamespace($state)
			&& in_array((int)$state['EDIT_FENCE_STATE'], [0, 1, 2], true);
	}

	private function saveRecoveryMismatch(): Result
	{
		return $this->failure(
			'The saved recovery authorization does not match the retained delivery.',
			'vibeoffice_save_recovery_mismatch',
		);
	}

	/** One current census per transition phase; its local debt index never outlives that phase. */
	public function getOldEditCensus(int $realObjectId, ?OpeningBudget $budget = null): array
	{
		$states = $localDebt = $localOpenTrace = $missingSources = [];
		$foreign = [];
		$namespaces = $this->getPlatformNamespace();
		$switched = $namespaces->hasSwitched();
		$query = Models\DocumentStateTable::query()->setSelect(SharedEditingSchema::documentFields())
			->where('OBJECT_ID', $realObjectId)->where('VERSION_ID', 0)
			->where('SESSION_TYPE', DocumentSession::TYPE_EDIT);
		foreach ($this->iterateRows($query, $budget) as $state)
		{
			if (!$namespaces->isCurrent((string)$state['NAMESPACE']))
			{
				$foreign[$state['HOST_DOC_KEY']] = true;
				continue;
			}
			$states[$state['HOST_DOC_KEY']] = $state;
		}
		$query = $this->localEditQuery($realObjectId);
		$lastId = 0;
		do
		{
			$this->checkCensusBudget($budget);
			$page = (clone $query)->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(300);
			$rows = self::hasOpenTransaction() ? self::fetchAllForUpdate($page) : $page->fetchAll();
			$this->checkCensusBudget($budget);
			$bindings = [];
			if ($rows !== [])
			{
				$registry = Models\PlatformSessionTable::query()
					->setSelect(['ID', 'HOST_DOC_KEY', 'DOCUMENT_SESSION_ID', 'STATUS'])
					->whereIn('DOCUMENT_SESSION_ID', array_column($rows, 'ID'));
				foreach ($this->iterateRows($registry, $budget) as $binding)
				{
					if (isset($foreign[$binding['HOST_DOC_KEY']])
						|| ($switched && !array_key_exists($binding['HOST_DOC_KEY'], $states)))
					{
						continue;
					}
					$bindings[(int)$binding['DOCUMENT_SESSION_ID']][$binding['HOST_DOC_KEY']] = true;
					if (in_array($binding['STATUS'], [
						Models\PlatformSessionTable::STATUS_ACTIVE, Models\PlatformSessionTable::STATUS_PENDING,
					], true) && !array_key_exists($binding['HOST_DOC_KEY'], $states))
					{
						$states[$binding['HOST_DOC_KEY']] = null;
					}
				}
			}
			foreach ($rows as $row)
			{
				$this->checkCensusBudget($budget);
				$lastId = (int)$row['ID'];
				$session = DocumentSession::buildFromArray($row);
				$key = HostDocumentKey::resolve($session);
				if (isset($foreign[$key]) || ($switched && !array_key_exists($key, $states)))
				{
					continue;
				}
				$vo = DocumentSessionManager::extractVoMetadata($session);
				$trace = self::hasOpenTrace($vo);
				$protected = OpenAttemptState::isFloorCorrupt($vo) || OpenAttemptState::protectsCarrier($vo);
				$localOpenTrace[$key] = ($localOpenTrace[$key] ?? false) || $trace || $protected;
				$debt = $protected
					|| ($session->isActive() && !isset($bindings[$lastId][$key]) && $trace);
				// An inactive or second carrier of this key makes the missing source ambiguous.
				if (array_key_exists($key, $localDebt) || !$session->isActive() || $trace || $protected)
				{
					unset($missingSources[$key]);
				}
				elseif (!isset($states[$key]) && $session->getExternalHash() === $key && !HostDocumentKey::isStable($key))
				{
					$context = $session->getContext();
					if ($context?->getObjectId() === $realObjectId
						&& (int)$context->getExternalLinkId() === (int)$session->getExternalLinkId())
					{
						$missingSources[$key] = [
							'id' => $lastId, 'userId' => (int)$row['USER_ID'], 'ownerId' => (int)$row['OWNER_ID'],
							'externalLinkId' => (int)$row['EXTERNAL_LINK_ID'], 'context' => $row['CONTEXT'],
						];
					}
				}
				$localDebt[$key] = ($localDebt[$key] ?? false) || $debt;
				if (($session->isActive() || $debt) && !array_key_exists($key, $states))
				{
					$states[$key] = null;
				}
			}
		}
		while (count($rows) === 300);

		$this->checkCensusBudget($budget);
		return compact('states', 'localDebt', 'localOpenTrace', 'missingSources');
	}

	public function isEmptyLegacyEditState(array $state, bool $localOpenTrace, ?OpeningBudget $budget): bool
	{
		return !$localOpenTrace && $this->hasEmptyLegacyPlatformState($state, $budget);
	}

	private function hasEmptyLegacyPlatformState(array $state, ?OpeningBudget $budget): bool
	{
		if (SharedSessionScope::version($state) !== 0
			|| (int)$state['SESSION_TYPE'] !== DocumentSession::TYPE_EDIT || (int)$state['VERSION_ID'] !== 0
			|| (int)$state['LAST_SNAPSHOT_SEQ'] !== 0 || (int)$state['CONFLICTED'] !== 0
			|| $state['CONFLICT_OBJECT_ID'] !== null || !array_key_exists('TERMINAL_PROOF', $state))
		{
			return false;
		}
		if ($state['TERMINAL_PROOF'] !== null)
		{
			try
			{
				$proof = Json::decode($state['TERMINAL_PROOF']);
			}
			catch (\Throwable)
			{
				return false;
			}
			if (!is_array($proof) || !TerminalProof::matchesRetiredAbsenceState($proof, $state))
			{
				return false;
			}
		}
		return $this->hasEmptyLegacyPlatformEvidence($state['HOST_DOC_KEY'], $budget);
	}

	private function hasEmptyLegacyPlatformEvidence(string $key, ?OpeningBudget $budget): bool
	{
		$tables = [
			Models\PlatformSessionTable::query()->where('HOST_DOC_KEY', $key),
			Models\SavedSnapshotTable::query()->where('HOST_DOC_KEY', $key),
			DeliveryTable::query()->where(Query::filter()->logic('or')->where('HOST_DOC_KEY', $key)
				->where(Query::filter()->whereNull('HOST_DOC_KEY')->where('EXTERNAL_HASH', $key))),
		];
		foreach ($tables as $query)
		{
			$this->checkCensusBudget($budget);
			$query->setSelect(['HOST_DOC_KEY'])->setLimit(1);
			if (self::hasOpenTransaction() ? self::fetchForUpdate($query) : $query->fetch())
			{
				return false;
			}
		}
		$this->checkCensusBudget($budget);

		return true;
	}

	/** Snapshot a legacy source for which there is no scoped state or recorded editing activity. */
	public function observeMissingLegacyRetirement(string $key, File $file, array $census, OpeningBudget $budget): ?array
	{
		$objectId = (int)$file->getId();
		if ($key === '' || HostDocumentKey::isStable($key) || $file->isDeleted()
			|| (int)$file->getRealObjectId() !== $objectId
			|| !array_key_exists($key, $census['states']) || $census['states'][$key] !== null
			|| ($census['localDebt'][$key] ?? false) || ($census['localOpenTrace'][$key] ?? false)
			|| !isset($census['missingSources'][$key]))
		{
			return null;
		}
		$state = self::hasOpenTransaction() ? $this->findStateForUpdate($key) : $this->getByKey($key);
		if ($state !== null || !$this->hasEmptyLegacyPlatformEvidence($key, $budget))
		{
			return null;
		}
		$source = $census['missingSources'][$key];
		// A legacy key is the local hash. Reject ambiguity across objects as well as within the file.
		$query = DocumentSessionTable::query()->setSelect(['ID'])->where('EXTERNAL_HASH', $key)->setLimit(2);
		$matches = self::hasOpenTransaction() ? self::fetchAllForUpdate($query) : $query->fetchAll();
		$this->checkCensusBudget($budget);
		if (count($matches) !== 1 || (int)$matches[0]['ID'] !== $source['id'])
		{
			return null;
		}

		return ['source' => $source, 'content' => $this->liveContent($file)];
	}

	/** Revalidate all signed absences against one locked census before fencing their unchanged sources. */
	public function storeMissingLegacyRetirements(
		int $objectId,
		array $receipts,
		OpeningBudget $budget,
		\Closure $revalidate,
	): Result
	{
		return $this->runLocked(
			'disk_vo_historical_' . $objectId,
			function () use ($objectId, $receipts, $budget, $revalidate): Result {
				$this->checkCensusBudget($budget);
				$file = $this->loadLockedFile($objectId);
				if ($file === null || $file->isDeleted() || (int)$file->getRealObjectId() !== $objectId)
				{
					return $this->sharedBusy();
				}
				$access = $revalidate($file);
				if (!$access->isSuccess())
				{
					return $access;
				}
				$census = $this->getOldEditCensus($objectId, $budget);
				$currentAuthority = $this->retirementAuthority();
				foreach ($receipts as $key => $receipt)
				{
					['source' => $expected, 'scope' => $authority, 'platformId' => $platformId] = $receipt;
					if ($this->observeMissingLegacyRetirement($key, $file, $census, $budget) !== $expected
						|| !SignatureStatus::isPlatformInstanceId($platformId)
						|| ($authority['platformId'] ?? $platformId) !== $platformId
						|| $currentAuthority !== $authority)
					{
						return $this->sharedBusy();
					}
					$this->checkCensusBudget($budget);
					$state = $this->missingLegacyState($key, $file) + [
						'EXTERNAL_LINK_ID' => $expected['source']['externalLinkId'],
						'EDIT_FENCE_STATE' => 2,
					];
					$added = Models\DocumentStateTable::add($state);
					if (!$added->isSuccess())
					{
						return $added;
					}
					$id = (int)$added->getId();
					$proof = TerminalProof::fromRetiredAbsence($state + ['ID' => $id], $authority['authority'], $platformId);
					$updated = Models\DocumentStateTable::update($id, ['TERMINAL_PROOF' => Json::encode($proof)]);
					$this->checkCensusBudget($budget);

					if (!$updated->isSuccess())
					{
						return $updated;
					}
				}
				return new Result();
			},
			timeout: 0,
			deadline: $budget->deadlineForOpen(),
		);
	}

	/** @return array{authority: string, platformId: ?string}|null */
	public function retirementAuthority(): ?array
	{
		$configuration = $this->configuration ?? ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration');
		$namespace = (new PlatformNamespace($configuration))->current();
		$keyId = $configuration->getKeyId();
		if ($namespace === null || !is_string($keyId) || $keyId === '')
		{
			return null;
		}
		$connection = OpenRecoveryBinding::calculateConnectionIdentity((string)$configuration->getServer(), $keyId);
		$policy = Application::getConnection()->isTableExists(SignaturePolicyTable::getTableName())
			? (new SignaturePolicyRepository())->getCurrent() : null;
		$boundConnection = $policy['OPEN_RECOVERY_BINDING']['connectionIdentity'] ?? $connection;
		if ($boundConnection !== $connection)
		{
			return null;
		}
		$platformId = $policy['PLATFORM_ID'] ?? null;
		$hostId = $policy['HOST_ID'] ?? null;

		return [
			'authority' => hash('sha256', $namespace . "\0" . $connection . "\0" . $platformId . "\0" . $hostId),
			'platformId' => $platformId,
		];
	}

	/**
	 * Cache the signed DS receipt for this exact state. It attests only to the absent platform room.
	 * Admission checks local editing debt for every key in one fresh census under the original file lock.
	 */
	public function storeAbsentRetirement(
		array $expected, string $authority, string $platformId, OpeningBudget $budget,
	): Result
	{
		$key = $expected['HOST_DOC_KEY'];
		$proof = TerminalProof::fromRetiredAbsence($expected, $authority, $platformId);

		return $this->withLockedDocument(
			$key,
			function (array $state, ?File $file) use ($proof, $authority, $platformId, $budget): Result {
				$this->checkCensusBudget($budget);
				$scope = $this->retirementAuthority();
				if (!$file || $file->isDeleted() || (int)$file->getRealObjectId() !== $proof['objectId']
					|| !$this->isInCurrentNamespace($state) || !TerminalProof::matchesRetiredAbsenceState($proof, $state)
					|| ($scope['authority'] ?? null) !== $authority
					|| ($scope['platformId'] ?? $platformId) !== $platformId)
				{
					return $this->sharedBusy();
				}
				if (!$this->hasEmptyLegacyPlatformState($state, $budget))
				{
					return $this->sharedBusy();
				}
				$encoded = Json::encode($proof);

				return $encoded === $state['TERMINAL_PROOF']
					? new Result()
					: Models\DocumentStateTable::update((int)$state['ID'], ['TERMINAL_PROOF' => $encoded]);
			},
			lockObject: true,
			deadline: $budget->deadlineForOpen(),
		);
	}

	private function localEditQuery(int $realObjectId): Query
	{
		return DocumentSessionTable::query()->setSelect(['*'])
			->where('OBJECT_ID', $realObjectId)->where('TYPE', DocumentSession::TYPE_EDIT)
			->where('SERVICE', DocumentService::Vibeoffice->value)
			->where(Query::filter()->logic('or')->whereNull('VERSION_ID')->where('VERSION_ID', 0));
	}

	/** @return \Generator<DocumentSession> */
	private function iterateLocalEditSessions(int $realObjectId, ?OpeningBudget $budget = null): \Generator
	{
		$query = $this->localEditQuery($realObjectId);
		foreach ($this->iterateRows($query, $budget) as $row)
		{
			yield DocumentSession::buildFromArray($row);
		}
	}

	/** Locking reads inside the final transaction avoid an earlier repeatable-read snapshot. */
	private function iterateRows(Query $query, ?OpeningBudget $budget = null): \Generator
	{
		$lastId = 0;
		do
		{
			$this->checkCensusBudget($budget);
			$page = (clone $query)->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(300);
			$rows = self::hasOpenTransaction() ? self::fetchAllForUpdate($page) : $page->fetchAll();
			$this->checkCensusBudget($budget);
			foreach ($rows as $row)
			{
				$this->checkCensusBudget($budget);
				$lastId = (int)$row['ID'];
				yield $row;
			}
		}
		while (count($rows) === 300);
	}

	private function checkCensusBudget(?OpeningBudget $budget): void
	{
		$budget?->requireTime();
	}

	/** The caller holds the document lock throughout copy preparation. */
	public function iteratePendingOpensForCopy(array $refused, OpeningBudget $budget): \Generator
	{
		$query = Models\PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', $refused['HOST_DOC_KEY'])->where('STATUS', Models\PlatformSessionTable::STATUS_PENDING)
			->whereNull('API_SESSION_ID')->whereNull('EDITOR_KEY')->whereNull('REV')->where('ACCESS_REVOKE_STATE', 0)
			->where('ACCESS_SOURCE_TYPE', $refused['ACCESS_SOURCE_TYPE'])
			->where('ACCESS_SOURCE_ID', (int)$refused['ACCESS_SOURCE_ID']);

		yield from $this->iterateRows($query, $budget);
	}

	/** Nullable revisions are excluded explicitly because PostgreSQL sorts nulls first in DESC order. */
	public function getPlacementRejection(array $state, array $placement, ?OpeningBudget $budget = null): ?string
	{
		$this->checkCensusBudget($budget);
		$editorKey = $placement['editorKey'] ?? null;
		$rev = $placement['rev'] ?? null;
		if (!is_string($editorKey) || $editorKey === '' || strlen($editorKey) > 255
			|| !is_int($rev) || $rev < 0 || $rev > 2_147_483_647)
		{
			return 'foreign_scope';
		}
		$query = Models\PlatformSessionTable::query()->setSelect(['ID', 'EDITOR_KEY', 'REV'])
			->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->whereNotNull('EDITOR_KEY')->whereNotNull('REV');
		$latest = (clone $query)->setOrder(['REV' => 'DESC', 'ID' => 'DESC'])->setLimit(1);
		$row = self::hasOpenTransaction() ? self::fetchForUpdate($latest) : $latest->fetch();
		if (!$row || (int)$row['REV'] < $rev)
		{
			return null;
		}
		if ((int)$row['REV'] > $rev)
		{
			return 'foreign_scope';
		}
		// A generation marker fences old events but does not admit an otherwise unknown editor key.
		foreach ($this->iterateRows($query->where('REV', $rev)->whereNotNull('API_SESSION_ID'), $budget) as $known)
		{
			if ($known['EDITOR_KEY'] === $editorKey)
			{
				return null;
			}
		}

		return self::REASON_PLACEMENT_CONFLICT;
	}

	public function acceptsPlacement(array $state, array $placement): bool
	{
		return $this->getPlacementRejection($state, $placement) === null;
	}

	/** A failover can replace the old registry row. Canonical editor keys retain the document hash. */
	public function isKnownHistoricalPlacement(array $state, string $editorKey, int $rev): bool
	{
		$query = Models\PlatformSessionTable::query()->setSelect(['EDITOR_KEY', 'REV'])
			->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->whereNotNull('EDITOR_KEY')
			->whereNotNull('API_SESSION_ID');
		$locked = self::hasOpenTransaction();
		$laterQuery = (clone $query)->where('REV', '>', $rev)->setOrder(['REV' => 'DESC', 'ID' => 'DESC'])->setLimit(1);
		$later = $locked ? self::fetchForUpdate($laterQuery) : $laterQuery->fetch();
		if (!$later)
		{
			return false;
		}
		$hash = substr($editorKey, 0, 43);
		if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $hash) === 1 && $editorKey === $hash . '.' . $rev
			&& $later['EDITOR_KEY'] === $hash . '.' . (int)$later['REV'])
		{
			return true;
		}

		$exactQuery = $query->where('REV', $rev)->where('EDITOR_KEY', $editorKey)->setLimit(1);
		$exact = $locked ? self::fetchForUpdate($exactQuery) : $exactQuery->fetch();

		return $exact && $exact['EDITOR_KEY'] === $editorKey;
	}

	/** The maximum known admitted revision, including terminated rows, identifies the terminal placement. */
	public function matchesTerminalPlacement(array $state, array $placement, ?OpeningBudget $budget = null): bool
	{
		if ($this->getPlacementRejection($state, $placement, $budget) !== null)
		{
			return false;
		}
		$query = Models\PlatformSessionTable::query()->setSelect(['ID', 'EDITOR_KEY', 'REV'])
			->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->whereNotNull('EDITOR_KEY')->whereNotNull('REV')
			->setOrder(['REV' => 'DESC', 'ID' => 'DESC'])->setLimit(1);
		if (SharedSessionScope::version($state) === 1)
		{
			// A generation marker fences late responses, but cannot establish an admitted placement.
			$query->whereNotNull('PLATFORM_USER_ID')->whereNotNull('OPEN_TOKEN')
				->whereNotNull('API_SESSION_ID')->where('DOCUMENT_SESSION_ID', '>', 0);
		}
		$this->checkCensusBudget($budget);
		$row = self::hasOpenTransaction() ? self::fetchForUpdate($query) : $query->fetch();

		return $row && $row['EDITOR_KEY'] === ($placement['editorKey'] ?? null)
			&& (int)$row['REV'] === ($placement['rev'] ?? null);
	}

	public function hasTerminalDebt(
		array $state,
		int $ownDeliveryId = 0,
		?array $savingPlacement = null,
		?bool $localDebt = null,
		?OpeningBudget $budget = null,
		?int $restoredSequence = null,
	): bool
	{
		return $this->findTerminalDebt(
			$state, $ownDeliveryId, $savingPlacement, $localDebt, $budget, $restoredSequence,
		) !== null;
	}

	/**
	 * The first editing debt that keeps the terminal evidence of the document open, or null without one.
	 * The descriptor holds only its kind and internal identifiers: a refused proof reports it to the
	 * platform, whose delivery journal is the record of the refusal that can be read without the portal.
	 *
	 * @return array{kind: string}|null
	 */
	public function findTerminalDebt(
		array $state,
		int $ownDeliveryId = 0,
		?array $savingPlacement = null,
		?bool $localDebt = null,
		?OpeningBudget $budget = null,
		?int $restoredSequence = null,
	): ?array
	{
		foreach ($this->iterateTerminalDebts(
			$state, $ownDeliveryId, $savingPlacement, $localDebt, $budget, $restoredSequence,
		) as $debt)
		{
			return $debt;
		}

		return null;
	}

	/** @return list<int>|null Earlier forcesave debts covered by a copy of the final save. */
	public function findRefusedForcesaveDebts(
		array $state,
		SaveRecoveryReference $reference,
		string $reason,
		bool $finalSave = false,
		?OpeningBudget $budget = null,
	): ?array
	{
		$ids = [];
		foreach ($this->iterateTerminalDebts(
			$state, $reference->deliveryId, $reference->placement(), budget: $budget, includeDelivery: true,
		) as $debt)
		{
			$delivery = $debt['delivery'] ?? null;
			if ($delivery === null || $delivery['HOST_DOC_KEY'] !== $state['HOST_DOC_KEY']
				|| !$this->matchesDeliveryNamespace($state, $delivery)
				|| $delivery['SOURCE'] !== 'forcesave'
				|| (int)$delivery['DELIVERY_ID'] <= 0 || (int)$delivery['SNAPSHOT_SEQ'] <= 0
				|| (int)$delivery['SNAPSHOT_SEQ'] >= $reference->snapshotSeq
				|| (int)$delivery['RESULT_OBJECT_ID'] !== 0 || $delivery['RESULT_VERSION_ID'] !== null
				|| $delivery['RESULT_CONTENT_VERSION'] !== null)
			{
				return null;
			}
			$refused = $delivery['STATUS'] === DeliveryTable::STATUS_DONE
				&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_REFUSED && $delivery['REASON'] === $reason;
			$covered = $finalSave
				&& in_array($delivery['STATUS'], [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED], true)
				&& in_array($delivery['OUTCOME'], [null, ''], true);
			if (!$refused && !$covered)
			{
				return null;
			}
			$ids[] = (int)$delivery['DELIVERY_ID'];
		}
		sort($ids, SORT_NUMERIC);

		return $ids;
	}

	/**
	 * @param list<array> $supersededOpenDeliveries
	 */
	private function iterateTerminalDebts(
		array $state,
		int $ownDeliveryId,
		?array $savingPlacement,
		?bool $localDebt = null,
		?OpeningBudget $budget = null,
		?int $restoredSequence = null,
		array &$supersededOpenDeliveries = [],
		bool $includeDelivery = false,
	): \Generator
	{
		$supersededOpenDeliveries = [];
		$this->checkCensusBudget($budget);
		$key = $state['HOST_DOC_KEY'];
		$query = Models\PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', $key);
		foreach ($this->iterateRows($query, $budget) as $row)
		{
			if ($row['STATUS'] === Models\PlatformSessionTable::STATUS_PENDING && !$this->isAnsweredPendingOpen($row))
			{
				yield self::registryDebt('open_pending', $row);
			}
			if ($row['STATUS'] === Models\PlatformSessionTable::STATUS_ACTIVE && (
				$savingPlacement === null || $row['EDITOR_KEY'] !== $savingPlacement['editorKey']
				|| (int)$row['REV'] !== $savingPlacement['rev']
			))
			{
				yield self::registryDebt('placement_active', $row);
			}
		}
		if ($localDebt === true)
		{
			yield ['kind' => 'local_debt'];
		}
		if ($localDebt === null)
		{
			// Stable orphan keys live in CONTEXT, so discovery must stay current and complete.
			// The enclosing live EDIT transaction owns the real file before any child rows.
			foreach ($this->iterateLocalEditSessions((int)$state['OBJECT_ID'], $budget) as $session)
			{
				if (HostDocumentKey::resolve($session) !== $key)
				{
					continue;
				}
				$vo = DocumentSessionManager::extractVoMetadata($session);
				if (OpenAttemptState::isFloorCorrupt($vo) || OpenAttemptState::protectsCarrier($vo))
				{
					yield ['kind' => 'open_attempt', 'document_session_id' => (int)$session->getId()];
					continue;
				}
				if ($session->isActive() && self::hasOpenTrace($vo))
				{
					$this->checkCensusBudget($budget);
					if (!$this->hasRegistryBinding($key, (int)$session->getId()))
					{
						yield ['kind' => 'session_unbound', 'document_session_id' => (int)$session->getId()];
					}
				}
			}
		}
		$query = DeliveryTable::query()->setSelect(['*'])
			->where(Query::filter()->logic('or')->where('HOST_DOC_KEY', $key)
				->where(Query::filter()->whereNull('HOST_DOC_KEY')->where('EXTERNAL_HASH', $key)))
			->where('EVENT', WebhookProcessor::EVENT_SAVED);
		$supersedingSequence = null;
		foreach ($this->iterateRows($query, $budget) as $delivery)
		{
			if ((int)$delivery['DELIVERY_ID'] === $ownDeliveryId)
			{
				continue;
			}
			if ($delivery['STATUS'] === DeliveryTable::STATUS_DONE
				&& $delivery['OUTCOME'] === DeliveryTable::OUTCOME_IGNORED
				&& in_array($delivery['REASON'], [
					DeliveryTable::REASON_CONFIRMED_OLDER_REVISION, DeliveryTable::REASON_PLATFORM_LOST,
				], true)
				&& $delivery['HOST_DOC_KEY'] === $key
				&& $this->matchesDeliveryNamespace($state, $delivery))
			{
				continue;
			}
			// The restored receipt can be recorded before aliases adopt it. Transition and GC still check the debt.
			if (
				$restoredSequence !== null
				&& (int)$delivery['SNAPSHOT_SEQ'] === $restoredSequence
				&& in_array($delivery['STATUS'], [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED], true)
			)
			{
				continue;
			}
			if (!in_array($delivery['STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true)
				|| ($delivery['OUTCOME'] ?? null) !== DeliveryTable::OUTCOME_APPLIED
				|| (int)$delivery['RESULT_OBJECT_ID'] <= 0)
			{
				$sequence = (int)($delivery['SNAPSHOT_SEQ'] ?? 0);
				$isClosedRefusal = $delivery['STATUS'] === DeliveryTable::STATUS_DONE
					&& in_array($delivery['OUTCOME'] ?? null,
						[DeliveryTable::OUTCOME_IGNORED, DeliveryTable::OUTCOME_REFUSED], true);
				$isOrdinaryOpen = !$isClosedRefusal && self::isOrdinaryOpenDelivery($delivery);
				if (($isClosedRefusal || $isOrdinaryOpen)
					&& $sequence > 0 && $sequence < (int)$state['LAST_SNAPSHOT_SEQ'])
				{
					$supersedingSequence ??= $this->getSupersedingSnapshotSequence($state, $budget);
					if ($sequence < $supersedingSequence)
					{
						if ($isOrdinaryOpen)
						{
							$supersededOpenDeliveries[] = $delivery;
						}
						continue;
					}
				}

				yield [
					'kind' => 'delivery_unsettled',
					'delivery_id' => (int)$delivery['DELIVERY_ID'],
					'status' => (string)$delivery['STATUS'],
					'outcome' => isset($delivery['OUTCOME']) ? (string)$delivery['OUTCOME'] : null,
					'snapshot_seq' => isset($delivery['SNAPSHOT_SEQ']) ? (int)$delivery['SNAPSHOT_SEQ'] : null,
				] + ($includeDelivery ? ['delivery' => $delivery] : []);
			}
		}

		$this->checkCensusBudget($budget);
	}

	public function deactivateStaleUnattemptedShells(string $hostDocKey, int $objectId): Result
	{
		if (!self::isDocumentLocked($hostDocKey) || !self::hasOpenTransaction())
		{
			return $this->failure('Document transaction is required.', 'vibeoffice_finalize_unlocked');
		}
		$query = $this->localEditQuery($objectId)
			->where('STATUS', DocumentSessionTable::STATUS_ACTIVE)
			->where('CREATE_TIME', '<=', DateTime::createFromTimestamp(time() - self::UNATTEMPTED_SHELL_MAX_AGE));
		$deactivated = [];
		foreach ($this->iterateRows($query) as $row)
		{
			$session = DocumentSession::buildFromArray($row);
			if (!$this->isUnattemptedShell($session, $hostDocKey))
			{
				continue;
			}
			$id = (int)$session->getId();
			$update = DocumentSessionTable::update($id, ['STATUS' => DocumentSessionTable::STATUS_NON_ACTIVE]);
			if (!$update->isSuccess())
			{
				return (new Result())->addErrors($update->getErrors());
			}
			$deactivated[] = $id;
		}

		return (new Result())->setData(['sessionIds' => $deactivated]);
	}

	private function isUnattemptedShell(DocumentSession $session, string $key): bool
	{
		return $session->isActive()
			&& HostDocumentKey::resolve($session) === $key
			&& self::isShellVo(DocumentSessionManager::extractVoMetadata($session))
			&& !$this->hasRegistryBinding($key, (int)$session->getId());
	}

	private static function isShellVo(array $vo): bool
	{
		return isset($vo[HostDocumentKey::CONTEXT_KEY]) && OpenAttemptState::hasNoOpenAttempt($vo);
	}

	private function hasRegistryBinding(string $key, int $documentSessionId): bool
	{
		$binding = Models\PlatformSessionTable::query()->setSelect(['ID'])
			->where('HOST_DOC_KEY', $key)
			->where('DOCUMENT_SESSION_ID', $documentSessionId)->setLimit(1);

		return (bool)(self::hasOpenTransaction() ? self::fetchForUpdate($binding) : $binding->fetch());
	}

	public function closeSupersededOpenDeliveries(
		string $hostDocKey,
		int $supersedingSequence,
		int $ownDeliveryId = 0,
		?DateTime $processedTime = null,
	): Result
	{
		if (!self::isDocumentLocked($hostDocKey) || !self::hasOpenTransaction())
		{
			return $this->failure('Closing superseded deliveries requires the document transaction.', 'vibeoffice_proof_unlocked');
		}
		if ($supersedingSequence <= 1)
		{
			return (new Result())->setData(['closedCount' => 0]);
		}
		$candidateIds = [];
		foreach ([
			Query::filter()->where('HOST_DOC_KEY', $hostDocKey),
			Query::filter()->whereNull('HOST_DOC_KEY')->where('EXTERNAL_HASH', $hostDocKey),
		] as $scopeFilter)
		{
			$query = DeliveryTable::query()
				->setSelect([
					'ID', 'DELIVERY_ID', 'STATUS', 'OUTCOME', 'REASON', 'SOURCE',
					'RESULT_OBJECT_ID', 'RESULT_VERSION_ID', 'RESULT_CONTENT_VERSION', 'NOTIFIED',
				])
				->where($scopeFilter)
				->where('EVENT', WebhookProcessor::EVENT_SAVED)
				->whereIn('STATUS', [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED])
				->whereIn('SOURCE', DeliveryTable::SUPERSEDABLE_SOURCES)
				->where('SNAPSHOT_SEQ', '>', 0)
				->where('SNAPSHOT_SEQ', '<', $supersedingSequence);
			$lastId = 0;
			do
			{
				$page = (clone $query)->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(300);
				$pageRows = $page->fetchAll();
				foreach ($pageRows as $delivery)
				{
					$id = (int)$delivery['ID'];
					$lastId = $id;
					if ((int)$delivery['DELIVERY_ID'] !== $ownDeliveryId && self::isOrdinaryOpenDelivery($delivery))
					{
						$candidateIds[$id] = $id;
					}
				}
			}
			while (count($pageRows) === 300);
		}
		if ($candidateIds === [])
		{
			return (new Result())->setData(['closedCount' => 0]);
		}
		ksort($candidateIds, SORT_NUMERIC);
		$lockedRows = [];
		foreach (array_chunk(array_values($candidateIds), 300) as $idChunk)
		{
			$lockQuery = DeliveryTable::query()
				->setSelect([
					'ID', 'DELIVERY_ID', 'HOST_DOC_KEY', 'EXTERNAL_HASH', 'EVENT', 'STATUS', 'OUTCOME', 'REASON',
					'SOURCE', 'SNAPSHOT_SEQ', 'RESULT_OBJECT_ID', 'RESULT_VERSION_ID', 'RESULT_CONTENT_VERSION', 'NOTIFIED',
				])
				->whereIn('ID', $idChunk)
				->setOrder(['ID' => 'ASC']);
			foreach (self::fetchAllForUpdate($lockQuery) as $delivery)
			{
				$matchesScope = $delivery['HOST_DOC_KEY'] === $hostDocKey
					|| (($delivery['HOST_DOC_KEY'] === null || $delivery['HOST_DOC_KEY'] === '')
						&& $delivery['EXTERNAL_HASH'] === $hostDocKey);
				$sequence = (int)($delivery['SNAPSHOT_SEQ'] ?? 0);
				if ($matchesScope
					&& $delivery['EVENT'] === WebhookProcessor::EVENT_SAVED
					&& $sequence > 0
					&& $sequence < $supersedingSequence
					&& (int)$delivery['DELIVERY_ID'] !== $ownDeliveryId
					&& self::isOrdinaryOpenDelivery($delivery))
				{
					$lockedRows[] = $delivery;
				}
			}
		}

		return $this->closeSupersededOpenDeliveryRows($hostDocKey, $lockedRows, $processedTime);
	}

	/**
	 * Only a delivery registered with an ordinary save source can be settled by a newer applied snapshot.
	 * A forgotten import may still become a recovery copy, and a row without a known source may be one.
	 */
	private static function isOrdinaryOpenDelivery(array $delivery): bool
	{
		return in_array($delivery['STATUS'], [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED], true)
			&& in_array($delivery['SOURCE'] ?? null, DeliveryTable::SUPERSEDABLE_SOURCES, true)
			&& in_array($delivery['OUTCOME'] ?? null, [null, ''], true)
			&& in_array($delivery['REASON'] ?? null, [null, ''], true)
			&& empty($delivery['RESULT_OBJECT_ID'])
			&& empty($delivery['RESULT_VERSION_ID'])
			&& empty($delivery['RESULT_CONTENT_VERSION'])
			&& (int)($delivery['NOTIFIED'] ?? 0) === 0;
	}

	private function closeSupersededOpenDeliveryRows(
		string $hostDocKey,
		array $deliveries,
		?DateTime $processedTime = null,
	): Result
	{
		if ($deliveries === [])
		{
			return (new Result())->setData(['closedCount' => 0]);
		}
		$settledAt = $processedTime ?? new DateTime();
		$fields = [
			'STATUS' => DeliveryTable::STATUS_DONE,
			'OUTCOME' => DeliveryTable::OUTCOME_IGNORED,
			'REASON' => 'stale_snapshot',
			'PROCESSED_TIME' => $settledAt,
		];
		$groups = ['scoped' => [], 'unscoped' => []];
		foreach ($deliveries as $delivery)
		{
			$unscoped = $delivery['HOST_DOC_KEY'] === null || $delivery['HOST_DOC_KEY'] === '';
			$groups[$unscoped ? 'unscoped' : 'scoped'][] = (int)$delivery['ID'];
		}
		foreach ($groups as $group => $ids)
		{
			$groupFields = $group === 'unscoped' ? $fields + ['HOST_DOC_KEY' => $hostDocKey] : $fields;
			foreach (array_chunk($ids, 300) as $idChunk)
			{
				$updated = DeliveryTable::updateMulti($idChunk, $groupFields);
				if (!$updated->isSuccess())
				{
					return (new Result())->addErrors($updated->getErrors());
				}
			}
		}

		return (new Result())->setData([
			'closedCount' => count($deliveries),
			'processedTime' => $settledAt,
		]);
	}

	/**
	 * A pending open whose every send the platform has answered cannot join the placement whose terminal
	 * evidence is stored: a closing placement admits no client, so such an attempt can only lead to a later
	 * placement. Counting it as a debt deadlocks a refused reopen against the final save it waits for.
	 * An unanswered or unknown send, a bound row, a stop or a reopen owner keeps the debt, and so does a
	 * shared editing admission: its grant ends only with the revoke acknowledgement of the platform.
	 */
	private function isAnsweredPendingOpen(array $row): bool
	{
		$token = $row['OPEN_TOKEN'] ?? null;
		if (!is_string($token) || $token === '' || $row['API_SESSION_ID'] !== null
			|| (int)($row['ACCESS_REVOKE_STATE'] ?? 0) !== 0
			|| (string)($row['PLATFORM_USER_ID'] ?? '') !== '')
		{
			return false;
		}
		$query = DocumentSessionTable::query()->setSelect(['*'])
			->where('ID', (int)$row['DOCUMENT_SESSION_ID'])
			->where('SERVICE', DocumentService::Vibeoffice->value);
		$carrier = self::hasOpenTransaction() ? self::fetchForUpdate($query) : $query->fetch();
		if (!$carrier)
		{
			return false;
		}
		$vo = DocumentSessionManager::extractVoMetadata(DocumentSession::buildFromArray($carrier));
		$attempt = OpenAttemptState::readMap($vo)[$token] ?? null;

		return OpenAttemptState::isValid($attempt)
			&& $attempt['fingerprint'] !== null
			&& !OpenAttemptState::hasDebt($attempt)
			&& !OpenAttemptState::hasUnfinishedRecovery($vo);
	}

	/**
	 * A session that never reserved an open has no editor that could join the placement: a legacy live EDIT
	 * open now requires a fresh shared admission, so neither the terminal proof nor the transition waits for it.
	 */
	private static function hasOpenTrace(array $vo): bool
	{
		if (($vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY] ?? []) !== [])
		{
			return true;
		}
		foreach (self::OPEN_TRACE_VO_KEYS as $key)
		{
			if (array_key_exists($key, $vo))
			{
				return true;
			}
		}

		return false;
	}

	private static function registryDebt(string $kind, array $row): array
	{
		$created = $row['CREATE_TIME'] ?? null;

		return [
			'kind' => $kind,
			'registry_id' => (int)$row['ID'],
			'document_session_id' => (int)$row['DOCUMENT_SESSION_ID'],
			'bound' => $row['API_SESSION_ID'] !== null,
			'rev' => $row['REV'] === null ? null : (int)$row['REV'],
			'revoke_state' => (int)($row['ACCESS_REVOKE_STATE'] ?? 0),
			'age_s' => $created instanceof DateTime ? max(0, time() - $created->getTimestamp()) : null,
		];
	}

	/** A completed refusal loses its byte obligation only to a later, durably applied snapshot. */
	private function getSupersedingSnapshotSequence(array $state, ?OpeningBudget $budget): int
	{
		$this->checkCensusBudget($budget);
		$sequence = (int)$state['LAST_SNAPSHOT_SEQ'];
		$query = Models\SavedSnapshotTable::query()->setSelect(['*'])
			->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])->where('SNAPSHOT_SEQ', $sequence);
		$receipt = self::hasOpenTransaction() ? self::fetchForUpdate($query) : $query->fetch();
		if (!$receipt || (int)$receipt['DELIVERY_ID'] <= 0
			|| !(((int)$receipt['RESULT_OBJECT_ID'] === (int)$state['OBJECT_ID']
					&& (int)$receipt['RESULT_VERSION_ID'] > 0)
				|| ((int)$state['CONFLICTED'] === 1 && (int)$state['CONFLICT_OBJECT_ID'] > 0
					&& (int)$receipt['RESULT_OBJECT_ID'] === (int)$state['CONFLICT_OBJECT_ID'])))
		{
			return 0;
		}
		$this->checkCensusBudget($budget);
		$query = DeliveryTable::query()->setSelect(['*'])
			->where('DELIVERY_ID', (int)$receipt['DELIVERY_ID'])->where('SNAPSHOT_SEQ', $sequence)
			->where('EVENT', WebhookProcessor::EVENT_SAVED)
			->where(Query::filter()->logic('or')->where('HOST_DOC_KEY', $state['HOST_DOC_KEY'])
				->where(Query::filter()->whereNull('HOST_DOC_KEY')->where('EXTERNAL_HASH', $state['HOST_DOC_KEY'])));
		$canonical = self::hasOpenTransaction() ? self::fetchForUpdate($query) : $query->fetch();
		if (!$canonical || $canonical['OUTCOME'] !== DeliveryTable::OUTCOME_APPLIED
			|| !in_array($canonical['STATUS'], [DeliveryTable::STATUS_APPLIED, DeliveryTable::STATUS_DONE], true))
		{
			return 0;
		}
		foreach (['RESULT_OBJECT_ID', 'RESULT_VERSION_ID', 'RESULT_CONTENT_VERSION'] as $field)
		{
			if (($receipt[$field] === null ? null : (int)$receipt[$field])
				!== ($canonical[$field] === null ? null : (int)$canonical[$field]))
			{
				return 0;
			}
		}

		return $sequence;
	}

	/** Called only by the signed terminal delivery transaction, after its content and registry writes. */
	public function storeTerminalProof(string $key, array $placement, int $deliveryId, ?array $receipt = null): Result
	{
		$stored = $this->writeTerminalProof($key, $placement, $deliveryId, $receipt);
		if (($stored->getData()['terminalProof'] ?? null) === self::TERMINAL_PROOF_DEFERRED)
		{
			try
			{
				$this->diagnosticLogger->info('vibeoffice state', [
					'operation' => 'save',
					'code' => 'terminal_proof_deferred',
					'delivery_id' => $deliveryId,
					'terminal_debt_kind' => $stored->getData()['terminalDebt']['kind'],
				]);
			}
			catch (\Throwable)
			{
				// Diagnostics must not hold the delivery.
			}
		}

		return $stored;
	}

	/**
	 * The terminal proof that a written save of an earlier room leaves on the document. The platform vouches that
	 * every newer room holds the saved content, so a no-change close of the terminal placement stays true for it:
	 * the close proof valid before the write is restated on the written content by the write itself, whatever
	 * the number, the order and the completion of such saves. Any other proof is dropped as on every write.
	 * Readers keep checking the placement and every editing debt; the save itself proves no placement.
	 * Only the content write may call it, with the state it read under the document lock in its transaction.
	 *
	 * @param array $written the state fields of the content write
	 * @return string|null the encoded proof
	 */
	public function getTerminalProofAfterPriorRoomSave(array $state, array $written): ?string
	{
		if (!self::isDocumentLocked((string)($state['HOST_DOC_KEY'] ?? '')) || !self::hasOpenTransaction())
		{
			return null;
		}
		try
		{
			$proof = Json::decode($state['TERMINAL_PROOF'] ?? '');
		}
		catch (\Throwable)
		{
			return null;
		}
		if (!is_array($proof) || !TerminalProof::isNotModifiedCloseOf($proof, $state)
			|| !TerminalProof::matchesState($proof, $state) || !$this->matchesTerminalPlacement($state, $proof))
		{
			return null;
		}

		return Json::encode(TerminalProof::fromNotModified($written + $state, $proof, $proof['deliveryId']));
	}

	/**
	 * Writes proof from a signed delivery or a verified platform response. The caller reports the outcome.
	 *
	 * @return Result data `terminalProof`: `stored`, `deferred` with the `terminalDebt` of an open in flight,
	 *     or `skipped` when the state or the placement admits no proof; a busy debt is the error
	 */
	private function writeTerminalProof(
		string $key,
		array $placement,
		int $deliveryId,
		?array $receipt = null,
		?OpeningBudget $budget = null,
		bool $reopenFromHost = false,
	): Result
	{
		if (!self::isDocumentLocked($key) || !self::hasOpenTransaction())
		{
			return $this->failure('Terminal proof requires the document transaction.', 'vibeoffice_proof_unlocked');
		}
		$this->checkCensusBudget($budget);
		$state = $this->findStateForUpdate($key);
		if (!$state || !array_key_exists('TERMINAL_PROOF', $state)
			|| ((int)($state['EDIT_FENCE_STATE'] ?? 0) === 2 && SharedSessionScope::version($state) === 0)
			|| SaveRecoveryReference::readCopyRecord($state) !== null
			|| !in_array(SharedSessionScope::version($state), [0, 1], true)
			|| (int)$state['SESSION_TYPE'] !== DocumentSession::TYPE_EDIT || (int)$state['VERSION_ID'] !== 0
			|| !$this->loadLockedFile((int)$state['OBJECT_ID']))
		{
			return self::terminalProofOutcome(self::TERMINAL_PROOF_SKIPPED);
		}
		if (!$this->matchesTerminalPlacement($state, $placement, $budget))
		{
			$pending = Models\PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
				->where('HOST_DOC_KEY', $key)->where('STATUS', Models\PlatformSessionTable::STATUS_PENDING);
			// An in-flight open may supply this exact placement later. Keep the signed event retryable.
			// An answered one cannot supply any placement any more, so it does not hold the event.
			foreach ($this->iterateRows($pending, $budget) as $row)
			{
				if (!$this->isAnsweredPendingOpen($row))
				{
					return $this->busyProof(
						'Terminal placement is waiting for an open response.',
						self::registryDebt('open_response', $row),
					);
				}
			}

			return self::terminalProofOutcome(self::TERMINAL_PROOF_SKIPPED);
		}
		$restoredSequence = ($receipt['SOURCE'] ?? null) === Models\SavedSnapshotTable::SOURCE_SAVE_AFTER_TRASH
			&& (int)$receipt['DELIVERY_ID'] === $deliveryId
			? (int)$receipt['SNAPSHOT_SEQ'] : null;
		$deferredDebt = null;
		$supersededOpenDeliveries = [];
		foreach ($this->iterateTerminalDebts(
			$state, $deliveryId, $receipt !== null ? $placement : null,
			budget: $budget, restoredSequence: $restoredSequence,
			supersededOpenDeliveries: $supersededOpenDeliveries,
		) as $debt)
		{
			if (in_array($debt['kind'], ['open_pending', 'open_attempt', 'session_unbound'], true))
			{
				$deferredDebt ??= $debt;
				continue;
			}

			return $this->busyProof('Terminal evidence is waiting for editing debts.', $debt);
		}
		if ($deferredDebt !== null)
		{
			return (new Result())->setData([
				'terminalProof' => self::TERMINAL_PROOF_DEFERRED,
				'terminalDebt' => $deferredDebt,
			]);
		}
		$this->checkCensusBudget($budget);
		$stateFields = [];
		if ($supersededOpenDeliveries !== [])
		{
			$settledAt = new DateTime();
			$settled = $this->closeSupersededOpenDeliveryRows(
				$state['HOST_DOC_KEY'], $supersededOpenDeliveries, $settledAt,
			);
			if (!$settled->isSuccess())
			{
				return $settled;
			}
			$stateFields['UPDATED_TIME'] = $settledAt;
		}
		$proof = match (true)
		{
			$receipt !== null => TerminalProof::fromSaved($state, $placement, $deliveryId, $receipt),
			$reopenFromHost => TerminalProof::forReopenFromHost($state, $placement, $deliveryId),
			default => TerminalProof::fromNotModified($state, $placement, $deliveryId),
		};
		$stateFields['TERMINAL_PROOF'] = Json::encode($proof);
		$updated = Models\DocumentStateTable::update((int)$state['ID'], $stateFields);

		return $updated->isSuccess() ? self::terminalProofOutcome(self::TERMINAL_PROOF_STORED) : $updated;
	}

	private static function terminalProofOutcome(string $outcome): Result
	{
		return (new Result())->setData(['terminalProof' => $outcome]);
	}

	/**
	 * Stores the no-change proof of a closed legacy placement that the platform reports as saved.
	 * The platform answer and the registry are the evidence: the placement must be the latest admitted
	 * one, and the regular terminal producer still checks every editing debt. The ledger keeps neither
	 * the placement nor the content outcome of a close, so the latest accepted close of the key is only
	 * the delivery the proof refers to. A proof of this very placement is kept; a stale one is replaced
	 * like on the signed delivery path.
	 *
	 * @param array{editorKey: string, rev: int} $placement named by the platform response
	 * @return Result data `outcome`: `stored` with `deliveryId`; `proof_present`; `scope`; `placement_mismatch`;
	 *     `close_delivery_missing`; `deferred` with the `terminalDebt` of an open in flight; or `skipped`.
	 *     A busy editing debt and a lock timeout are errors.
	 */
	public function storeVerifiedTransitionProof(
		string $key,
		array $placement,
		?OpeningBudget $budget = null,
		bool $reopenFromHost = false,
	): Result
	{
		return $this->withLockedDocument(
			$key,
			function (array $state) use ($key, $placement, $budget, $reopenFromHost): Result {
				$this->checkCensusBudget($budget);
				if (SharedSessionScope::version($state) !== 0
					|| (int)$state['SESSION_TYPE'] !== DocumentSession::TYPE_EDIT || (int)$state['VERSION_ID'] !== 0)
				{
					return (new Result())->setData(['outcome' => 'scope']);
				}
				if ((int)($state['EDIT_FENCE_STATE'] ?? 0) === 2
					|| self::isTransitionProofOf($state, $placement, $reopenFromHost))
				{
					return (new Result())->setData(['outcome' => 'proof_present']);
				}
				if (!$this->matchesTerminalPlacement($state, $placement, $budget))
				{
					return (new Result())->setData(['outcome' => 'placement_mismatch']);
				}
				$close = DeliveryTable::query()
					->setSelect(['DELIVERY_ID'])
					->where('HOST_DOC_KEY', $key)
					->whereIn('NAMESPACE', $this->getPlatformNamespace()->equivalentValues((string)$state['NAMESPACE']))
					->where('EVENT', WebhookProcessor::EVENT_SESSION_CLOSED)
					->where('STATUS', DeliveryTable::STATUS_DONE)
					->setOrder(['ID' => 'DESC'])
					->setLimit(1)
					->fetch()
				;
				$deliveryId = (int)($close['DELIVERY_ID'] ?? 0);
				if ($deliveryId <= 0)
				{
					return (new Result())->setData(['outcome' => 'close_delivery_missing']);
				}
				$stored = $this->writeTerminalProof(
					$key, $placement, $deliveryId, budget: $budget, reopenFromHost: $reopenFromHost,
				);
				if (!$stored->isSuccess())
				{
					return $stored;
				}

				return (new Result())->setData([
					'outcome' => $stored->getData()['terminalProof'],
					'deliveryId' => $deliveryId,
					'terminalDebt' => $stored->getData()['terminalDebt'] ?? null,
				]);
			},
			deadline: $budget?->deadlineForOpen(),
		);
	}

	/** Capture the authorized census row and real file before asking the platform for the transition verdict. */
	public function observeDeferredTransition(array $state, File $file): ?array
	{
		if ((int)$file->getId() !== (int)$file->getRealObjectId() || $file->isDeleted()
			|| !array_key_exists('TERMINAL_PROOF', $state) || (int)$state['OBJECT_ID'] !== (int)$file->getId()
			|| SharedSessionScope::version($state) !== 0 || (int)$state['EDIT_FENCE_STATE'] !== 0
			|| (int)$state['VERSION_ID'] !== 0 || (int)$state['SESSION_TYPE'] !== DocumentSession::TYPE_EDIT
			|| !$this->isViewNamespaceCurrent($state))
		{
			return null;
		}
		return ['state' => $state, 'file' => $this->liveContent($file)];
	}

	public function storeDeferredTransition(
		string $hostDocKey,
		string $stage,
		OpeningBudget $budget,
		array $expected,
		?\Closure $revalidate = null,
	): Result
	{
		$observed = $expected['state'] ?? null;
		if (!TerminalProof::isDeferredStage($stage) || $budget->remainingMs() <= 0
			|| !is_array($observed) || ($observed['HOST_DOC_KEY'] ?? null) !== $hostDocKey
			|| self::hasOpenTransaction() || self::holdsAnyLock())
		{
			return $this->sharedBusy();
		}
		$proof = TerminalProof::fromDeferredTransition($observed, $stage);
		return $this->withLockedDocument($hostDocKey, function (array $state, ?File $file) use (
			$expected, $observed, $proof, $budget, $revalidate,
		): Result {
			$this->checkCensusBudget($budget);
			$current = $file ? $this->observeDeferredTransition($state, $file) : null;
			if ($current === null || (int)$state['ID'] !== (int)$observed['ID'] || (int)$state['OBJECT_ID'] !== (int)$observed['OBJECT_ID'])
			{
				return $this->sharedBusy();
			}
			if ($revalidate !== null && !$revalidate($file)->isSuccess())
			{
				return $this->failure('The editing source changed.', 'vibeoffice_access_denied');
			}
			if (array_key_exists('retirementAuthority', $expected)
				&& ($expected['retirementAuthority'] === null || $expected['retirementAuthority'] !== ($this->retirementAuthority()['authority'] ?? null)))
			{
				return $this->sharedBusy();
			}
			$existing = $this->readDeferredTransitionProof($state);
			if ($state['TERMINAL_PROOF'] !== null && ($existing['kind'] ?? null) !== 'transition_deferred')
			{
				// prepare() must verify this proof from a fresh census. The writer of the observed outcome wins.
				return (new Result())->setData(['outcome' => 'proof_present']);
			}
			if ($expected['file'] !== $current['file'] || !TerminalProof::matchesDeferredTransition($proof, $state)
				|| $this->hasTerminalDebt($state, budget: $budget))
			{
				return $this->sharedBusy();
			}
			$this->checkCensusBudget($budget);
			if ($existing !== null && TerminalProof::matchesDeferredTransition($existing, $state))
			{
				return (new Result())->setData(['outcome' => 'already_deferred']);
			}
			if ($state['TERMINAL_PROOF'] !== $observed['TERMINAL_PROOF'])
			{
				return $this->sharedBusy();
			}
			$stored = Models\DocumentStateTable::update((int)$state['ID'], ['TERMINAL_PROOF' => Json::encode($proof)]);
			$this->checkCensusBudget($budget);
			return $stored->isSuccess() ? (new Result())->setData(['outcome' => 'stored']) : $stored;
		}, lockObject: true, deadline: $budget->deadlineForOpen());
	}

	/** Only SharedEditTransition may use this for admitting a new generation; it never finalizes the old one. */
	public function canReuseDeferredTransition(array $state, bool $localDebt, ?OpeningBudget $budget): bool
	{
		if ($localDebt || ($budget !== null && $budget->remainingMs() <= 0) || !$this->isViewNamespaceCurrent($state))
		{
			return false;
		}
		$proof = $this->readDeferredTransitionProof($state);
		return $proof !== null && TerminalProof::matchesDeferredTransition($proof, $state)
			&& !$this->hasTerminalDebt($state, localDebt: $localDebt, budget: $budget)
			&& ($budget === null || $budget->remainingMs() > 0);
	}

	private function readDeferredTransitionProof(array $state): ?array
	{
		if (!is_string($state['TERMINAL_PROOF'] ?? null))
		{
			return null;
		}
		try
		{
			$proof = Json::decode($state['TERMINAL_PROOF']);
			return is_array($proof) ? $proof : null;
		}
		catch (\Bitrix\Main\ArgumentException)
		{
			return null;
		}
	}

	/** Platform retirement precedes this single local transaction for all confirmed keys. */
	public function storeHistoricalConfirmations(
		int $objectId,
		array $retirements,
		string $authority,
		int $userId,
		OpeningBudget $budget,
		\Closure $validate,
	): Result
	{
		return $this->runLocked(
			'disk_vo_historical_' . $objectId,
			function () use ($objectId, $retirements, $authority, $userId, $budget, $validate): Result {
				$this->checkCensusBudget($budget);
				$file = $this->loadLockedFile($objectId);
				if ($file === null || $file->isDeleted() || (int)$file->getRealObjectId() !== $objectId)
				{
					return $this->failure(
						'Editing recovery is unavailable.', 'vibeoffice_historical_confirmation_unavailable',
					);
				}
				$census = $this->getOldEditCensus($objectId, $budget);
				if (!$validate($file, $census))
				{
					return $this->failure(
						'Editing recovery is unavailable.', 'vibeoffice_historical_confirmation_unavailable',
					);
				}
				foreach ($retirements as $key => $deliveryIds)
				{
					$this->checkCensusBudget($budget);
					if (!array_key_exists($key, $census['states']))
					{
						return $this->sharedBusy();
					}
					$state = $census['states'][$key];
					if ($state === null)
					{
						if ($this->findStateForUpdate($key) !== null)
						{
							return $this->sharedBusy();
						}
						$state = $this->missingLegacyState($key, $file);
					}
					elseif (SharedSessionScope::version($state) !== 0 || !$this->isInCurrentNamespace($state))
					{
						return $this->sharedBusy();
					}
					$proof = TerminalProof::fromHistoricalConfirmation($state, $authority, $userId, $deliveryIds);
					$fields = [
						'TERMINAL_PROOF' => Json::encode($proof),
						'EDIT_FENCE_STATE' => 2,
						'UPDATED_TIME' => new DateTime(),
					];
					$result = isset($state['ID'])
						? Models\DocumentStateTable::update((int)$state['ID'], $fields)
						: Models\DocumentStateTable::add($fields + $state);
					if (!$result->isSuccess())
					{
						return $result;
					}
				}
				$this->checkCensusBudget($budget);

				return new Result();
			},
			timeout: 0,
			deadline: $budget->deadlineForOpen(),
		);
	}

	private function missingLegacyState(string $key, File $file): array
	{
		return $this->liveContent($file) + [
			'HOST_DOC_KEY' => $key,
			'NAMESPACE' => $this->getPlatformNamespace()->current() ?? '',
			'OBJECT_ID' => (int)$file->getId(),
			'SESSION_TYPE' => DocumentSession::TYPE_EDIT,
			'CONTENT_GENERATION' => hash('sha256', 'historical-retirement:' . $key),
			'KEY_MODE' => HostDocumentKey::isStable($key) ? HostDocumentKey::MODE_STABLE : HostDocumentKey::MODE_LEGACY,
		];
	}

	/** A proof of another placement or of an earlier content baseline is stale and gets replaced. */
	private static function isTransitionProofOf(
		array $state, array $placement, bool $reopenFromHost,
	): bool
	{
		try
		{
			$proof = Json::decode($state['TERMINAL_PROOF'] ?? '');
		}
		catch (\Throwable)
		{
			return false;
		}

		return is_array($proof)
			&& (TerminalProof::matchesState($proof, $state)
				|| ($reopenFromHost && TerminalProof::matchesReopenFromHost($proof, $state)))
			&& $proof['editorKey'] === $placement['editorKey'] && $proof['rev'] === $placement['rev'];
	}

	public function invalidateTerminalProof(string $key): Result
	{
		if (!self::isDocumentLocked($key) || !self::hasOpenTransaction())
		{
			return $this->failure('Proof invalidation requires the document transaction.', 'vibeoffice_proof_unlocked');
		}
		$state = $this->findStateForUpdate($key);
		return $state && array_key_exists('TERMINAL_PROOF', $state) && $state['TERMINAL_PROOF'] !== null
			&& (int)($state['EDIT_FENCE_STATE'] ?? 0) !== 2
			&& SaveRecoveryReference::readCopyRecord($state) === null
			? Models\DocumentStateTable::update((int)$state['ID'], ['TERMINAL_PROOF' => null])
			: new Result();
	}

	/**
	 * Lock order: document named lock, transaction, existing live EDIT file, state/session/ledger rows.
	 * The callback must not perform network I/O. Nested transactions leave the caller's commit intact.
	 * Required-file callers fail when it is absent; an old send can still settle after its file was removed.
	 * Audited file changes own the transaction and cannot join an external SQL transaction.
	 *
	 * @param callable(array, ?File): Result $mutation
	 */
	public function withLockedDocument(
		string $hostDocKey,
		callable $mutation,
		bool $lockObject = false,
		bool $auditFileChanges = false,
		?float $deadline = null,
	): Result
	{
		return $this->withDocumentLocks($hostDocKey, $mutation, $lockObject, false, $auditFileChanges, $deadline);
	}

	/** Maintenance must still revoke the grant if its real file was permanently deleted. */
	public function withLockedExistingFile(string $hostDocKey, callable $mutation, float $deadline): Result
	{
		return $this->withDocumentLocks($hostDocKey, $mutation, false, true, false, $deadline);
	}

	private function withDocumentLocks(
		string $hostDocKey,
		callable $mutation,
		bool $lockObject,
		bool $lockIfPresent,
		bool $auditFileChanges,
		?float $deadline,
	): Result
	{
		$lookup = null;
		return $this->runLocked(
			self::getDocumentLockName($hostDocKey),
			function () use ($hostDocKey, $mutation, $lockObject, $lockIfPresent, &$lookup): Result {
				$file = null;
				$liveEdit = $lookup && (int)$lookup['SESSION_TYPE'] === DocumentSession::TYPE_EDIT
					&& (int)$lookup['VERSION_ID'] === 0;
				if ($lockObject)
				{
					if (!$lookup)
					{
						return $this->documentNotFound('state_missing');
					}
					$objectId = (int)($lookup['OBJECT_ID'] ?? 0);
					if ($objectId <= 0)
					{
						return $this->documentNotFound('invalid_object_id');
					}
					$file = $this->loadLockedFile($objectId);
					if (!$file)
					{
						return $this->documentNotFound('file_missing');
					}
				}
				elseif ($liveEdit || ($lockIfPresent && $lookup))
				{
					// Missing files must not prevent the settlement of an outstanding send.
					$file = (int)($lookup['OBJECT_ID'] ?? 0) > 0
						? $this->loadLockedFile((int)$lookup['OBJECT_ID']) : null;
				}

				// All live EDIT writers take the existing real file before state/registry/local rows.
				$state = $lockObject || $lockIfPresent || $liveEdit ? $this->findStateForUpdate($hostDocKey) : $lookup;
				if (!$state)
				{
					return $this->documentNotFound('state_missing');
				}

				return $mutation($state, $file);
			},
			$auditFileChanges,
			$deadline === null ? self::LOCK_TIMEOUT : 0,
			$deadline,
			function () use ($hostDocKey, &$lookup): void {
				// Identify the immutable scope before starting a new RR snapshot.
				$lookup = $this->getByKey($hostDocKey);
			},
		);
	}

	public static function getDocumentLockName(string $hostDocKey): string
	{
		return 'disk_vo_document_' . md5($hostDocKey);
	}

	/**
	 * Runs the action under the lock of the document alone, with no transaction and no state required: the action may
	 * wait for the platform, and the opens of the document, reserved under the same lock, wait for it.
	 */
	public function withDocumentLockOnly(string $hostDocKey, callable $action, int $timeout = self::LOCK_TIMEOUT): Result
	{
		$lockName = self::getDocumentLockName($hostDocKey);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			if (!self::acquireLock($connection, $lockName, $timeout))
			{
				return $this->failure('Could not lock the Vibeoffice document.', 'vibeoffice_lock_timeout');
			}
			try
			{
				return $action();
			}
			finally
			{
				self::releaseLock($connection, $lockName);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function withPrimaryTransaction(callable $mutation): Result
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->runTransaction($mutation);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	public function registerSharedSavedDelivery(string $hostDocKey, callable $register): Result
	{
		if (self::hasOpenTransaction() || self::holdsAnyLock())
		{
			return $this->failure('Saved registration requires its own transaction.', 'vibeoffice_registry_busy');
		}

		$lookup = $this->getByKey($hostDocKey);
		return $this->withPrimaryTransaction(function () use ($hostDocKey, $register, $lookup): Result {
			$objectId = (int)($lookup['OBJECT_ID'] ?? 0);
			if ($objectId > 0)
			{
				$this->loadLockedFile($objectId);
			}
			$state = $this->findStateForUpdate($hostDocKey);
			if (!$state || (int)$state['OBJECT_ID'] !== $objectId
				|| !HostDocumentKey::matchesSharedEditScope($state, $hostDocKey)
				|| ((int)$state['EDIT_FENCE_STATE'] === 2 && SaveRecoveryReference::readCopyRecord($state) === null)
				|| !in_array((int)$state['EDIT_FENCE_STATE'], [0, 1, 2], true))
			{
				return $this->failure('The shared registry is unavailable.', 'vibeoffice_registry_busy');
			}

			return $register($state);
		});
	}

	/** Locking read of an ORM query. The whole module goes through this method instead of its own SQL. */
	public static function fetchForUpdate(Query $query): ?array
	{
		return self::queryForUpdate($query)->fetch() ?: null;
	}

	/** @return array[] */
	public static function fetchAllForUpdate(Query $query): array
	{
		return self::queryForUpdate($query)->fetchAll();
	}

	/** Current reads bypass an older external RR snapshot without taking exclusive source locks. */
	public static function fetchAllForShare(Query $query): array
	{
		$connection = Application::getConnection();
		$suffix = $connection->getType() === 'pgsql' ? ' FOR SHARE' : ' LOCK IN SHARE MODE';
		return $connection->query($query->getQuery() . $suffix)->fetchAll();
	}

	public static function fetchForShare(Query $query): ?array
	{
		return self::fetchAllForShare((clone $query)->setLimit(1))[0] ?? null;
	}

	/**
	 * Orders candidate object IDs from ancestors to descendants using discovered path rows,
	 * breaking ties by ascending ID so parent folders are locked before their subtree items.
	 */
	public static function orderObjectIdsTopologically(array $candidateIds, array $discoveredPathRows): array
	{
		$nodes = [];
		foreach ($candidateIds as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$nodes[$id] = $id;
			}
		}
		ksort($nodes, SORT_NUMERIC);
		if (count($nodes) <= 1)
		{
			return array_values($nodes);
		}

		$children = array_fill_keys(array_keys($nodes), []);
		$inDegree = array_fill_keys(array_keys($nodes), 0);
		$addEdge = static function (int $fromId, int $toId) use (&$children, &$inDegree, $nodes): void {
			if (
				$fromId > 0
				&& $toId > 0
				&& $fromId !== $toId
				&& isset($nodes[$fromId], $nodes[$toId])
				&& !isset($children[$fromId][$toId])
			)
			{
				$children[$fromId][$toId] = $toId;
				$inDegree[$toId]++;
			}
		};
		$depthsByObject = [];
		foreach ($discoveredPathRows as $row)
		{
			$parentId = (int)($row['PARENT_ID'] ?? 0);
			$objectId = (int)($row['OBJECT_ID'] ?? 0);
			$addEdge($parentId, $objectId);
			if ($parentId > 0 && $objectId > 0 && array_key_exists('DEPTH_LEVEL', $row))
			{
				$depthsByObject[$objectId][] = ['parentId' => $parentId, 'depth' => (int)$row['DEPTH_LEVEL']];
			}
		}
		foreach ($depthsByObject as $entries)
		{
			usort(
				$entries,
				static fn(array $a, array $b): int => ($b['depth'] <=> $a['depth']) ?: ($a['parentId'] <=> $b['parentId']),
			);
			$levels = [];
			foreach ($entries as $entry)
			{
				$levels[$entry['depth']][$entry['parentId']] = $entry['parentId'];
			}
			$levelGroups = array_values($levels);
			$levelCount = count($levelGroups);
			for ($i = 1; $i < $levelCount; $i++)
			{
				foreach ($levelGroups[$i - 1] as $upperParentId)
				{
					foreach ($levelGroups[$i] as $lowerParentId)
					{
						$addEdge($upperParentId, $lowerParentId);
					}
				}
			}
		}

		$zeroQueue = new \SplPriorityQueue();
		$zeroQueue->setExtractFlags(\SplPriorityQueue::EXTR_DATA);
		foreach ($nodes as $id)
		{
			if ($inDegree[$id] === 0)
			{
				$zeroQueue->insert($id, -$id);
			}
		}

		$ordered = [];
		$remaining = $nodes;
		while ($remaining !== [])
		{
			$picked = null;
			while (!$zeroQueue->isEmpty())
			{
				$candidate = (int)$zeroQueue->extract();
				if (isset($remaining[$candidate]))
				{
					$picked = $candidate;
					break;
				}
			}
			if ($picked === null)
			{
				foreach ($remaining as $id)
				{
					if ($picked === null || $inDegree[$id] < $inDegree[$picked])
					{
						$picked = $id;
					}
				}
			}
			unset($remaining[$picked]);
			$ordered[] = $picked;
			foreach ($children[$picked] as $childId)
			{
				if (isset($remaining[$childId]))
				{
					$inDegree[$childId]--;
					if ($inDegree[$childId] <= 0)
					{
						$zeroQueue->insert($childId, -$childId);
					}
				}
			}
		}

		return $ordered;
	}

	/**
	 * Acquires shared locks on b_disk_object in a single query ordered by the given topological sequence,
	 * ensuring primary-key index scans cannot lock a descendant with a smaller ID before its ancestor.
	 */
	public static function lockObjectsForShare(array $orderedObjectIds, array $select = ['*']): array
	{
		$ids = [];
		$seen = [];
		$isAscending = true;
		$lastId = 0;
		foreach ($orderedObjectIds as $id)
		{
			$id = (int)$id;
			if ($id <= 0 || isset($seen[$id]))
			{
				continue;
			}
			$seen[$id] = true;
			if ($lastId > 0 && $id <= $lastId)
			{
				$isAscending = false;
			}
			$ids[] = $id;
			$lastId = $id;
		}
		if ($ids === [])
		{
			return [];
		}
		if (self::$preLockedObjects !== null)
		{
			$rows = [];
			foreach ($ids as $id)
			{
				if (isset(self::$preLockedObjects[$id]))
				{
					$rows[] = self::$preLockedObjects[$id];
				}
			}

			return $rows;
		}

		$connection = Application::getConnection();
		$isMysql = $connection->getType() === 'mysql';
		$suffix = $connection->getType() === 'pgsql' ? ' FOR SHARE' : ' LOCK IN SHARE MODE';
		if ($isAscending)
		{
			$sql = ObjectTable::query()
				->setSelect($select)
				->whereIn('ID', $ids)
				->setOrder(['ID' => 'ASC'])
				->getQuery();
			if ($isMysql)
			{
				$sql = preg_replace(
					'/(\bFROM\s+`?b_disk_object`?\s+`?[A-Za-z0-9_]+`?)/i',
					'$1 FORCE INDEX (PRIMARY)',
					$sql,
					1,
				) ?? $sql;
			}

			return $connection->query($sql . $suffix)->fetchAll();
		}

		$sql = ObjectTable::query()
			->setSelect($select)
			->whereIn('ID', $ids)
			->getQuery();
		if ($isMysql)
		{
			$unionParts = [];
			foreach ($ids as $seq => $id)
			{
				$unionParts[] = $seq === 0
					? 'SELECT ' . $id . ' AS `ORD_ID`, 0 AS `ORD_SEQ`'
					: 'UNION ALL SELECT ' . $id . ', ' . $seq;
			}
			$derived = '(' . implode(' ', $unionParts) . ') `disk_vo_ord`';
			$sql = preg_replace(
				'/\bFROM\s+`?b_disk_object`?\s+`?([A-Za-z0-9_]+)`?\s+WHERE\s+.*$/is',
				'FROM ' . $derived . ' STRAIGHT_JOIN `b_disk_object` `$1` FORCE INDEX (PRIMARY) ON `$1`.`ID` = `disk_vo_ord`.`ORD_ID` ORDER BY `disk_vo_ord`.`ORD_SEQ` ASC',
				$sql,
				1,
			) ?? $sql;

			return $connection->query($sql . $suffix)->fetchAll();
		}

		$cases = [];
		foreach ($ids as $seq => $id)
		{
			$cases[] = 'WHEN ' . $id . ' THEN ' . $seq;
		}
		$orderExpr = 'CASE "disk_internals_object"."id" ' . implode(' ', $cases) . ' ELSE ' . count($ids) . ' END ASC';

		return $connection->query($sql . ' ORDER BY ' . $orderExpr . $suffix)->fetchAll();
	}

	/**
	 * Pre-locks all candidate b_disk_object rows in a single topological query before any
	 * secondary table (b_disk_attached_object, b_disk_external_link, b_disk_object_path,
	 * b_disk_unified_link_access, b_disk_object_options, b_disk_version) is locked.
	 */
	public static function withPreLockedObjects(
		array $seedObjectIds,
		array $seedExternalLinkIds,
		array $seedShortCodes,
		array $seedAttachedIds,
		bool $includeObjectPaths,
		callable $callback,
	): mixed
	{
		if (self::$preLockedObjects !== null || !self::shouldBypassRepeatableRead())
		{
			return $callback();
		}

		$candidateObjectIds = [];
		$realFileIds = [];
		foreach ($seedObjectIds as $id)
		{
			$id = (int)$id;
			if ($id > 0)
			{
				$candidateObjectIds[$id] = $id;
				$realFileIds[$id] = $id;
			}
		}

		$attachedIds = array_values(array_unique(array_filter(
			array_map('intval', $seedAttachedIds),
			static fn(int $id): bool => $id > 0,
		)));
		if ($attachedIds !== [])
		{
			sort($attachedIds, SORT_NUMERIC);
			$discoveredAttached = self::discoverRowsForFreshRead(
				\Bitrix\Disk\Internals\AttachedObjectTable::query()
					->setSelect(['ID', 'OBJECT_ID'])
					->whereIn('ID', $attachedIds)
					->setOrder(['ID' => 'ASC']),
			);
			if ($discoveredAttached === null)
			{
				self::$preLockedObjects = [];
				try
				{
					return $callback();
				}
				finally
				{
					self::$preLockedObjects = null;
				}
			}
			foreach ($discoveredAttached as $row)
			{
				$objectId = (int)($row['OBJECT_ID'] ?? 0);
				if ($objectId > 0)
				{
					$candidateObjectIds[$objectId] = $objectId;
					$realFileIds[$objectId] = $objectId;
				}
			}
		}

		$linkIds = array_values(array_unique(array_filter(
			array_map('intval', $seedExternalLinkIds),
			static fn(int $id): bool => $id > 0,
		)));
		$shortCodes = array_values(array_unique(array_filter(
			array_map('strval', $seedShortCodes),
			static fn(string $code): bool => $code !== '',
		)));
		$linkTargetIds = [];
		if ($linkIds !== [] || $shortCodes !== [])
		{
			sort($linkIds, SORT_NUMERIC);
			sort($shortCodes, SORT_STRING);
			$linkQuery = \Bitrix\Disk\Internals\ExternalLinkTable::query()
				->setSelect(['ID', 'OBJECT_ID'])
				->setOrder(['ID' => 'ASC']);
			if ($linkIds !== [] && $shortCodes !== [])
			{
				$linkQuery->where(
					Query::filter()
						->logic('or')
						->whereIn('ID', $linkIds)
						->whereIn('CODE', $shortCodes),
				);
			}
			elseif ($linkIds !== [])
			{
				$linkQuery->whereIn('ID', $linkIds);
			}
			else
			{
				$linkQuery->whereIn('CODE', $shortCodes);
			}
			$discoveredLinks = self::discoverRowsForFreshRead($linkQuery);
			if ($discoveredLinks === null)
			{
				self::$preLockedObjects = [];
				try
				{
					return $callback();
				}
				finally
				{
					self::$preLockedObjects = null;
				}
			}
			foreach ($discoveredLinks as $row)
			{
				$objectId = (int)($row['OBJECT_ID'] ?? 0);
				if ($objectId > 0)
				{
					$candidateObjectIds[$objectId] = $objectId;
					$linkTargetIds[$objectId] = $objectId;
				}
			}
		}

		$hasFolderLinkTarget = false;
		if ($candidateObjectIds !== [])
		{
			$baseIds = array_values($candidateObjectIds);
			sort($baseIds, SORT_NUMERIC);
			$discoveredBase = self::discoverRowsForFreshRead(
				ObjectTable::query()
					->setSelect(['ID', 'REAL_OBJECT_ID', 'TYPE'])
					->whereIn('ID', $baseIds)
					->setOrder(['ID' => 'ASC']),
			);
			if ($discoveredBase === null)
			{
				self::$preLockedObjects = [];
				try
				{
					return $callback();
				}
				finally
				{
					self::$preLockedObjects = null;
				}
			}
			foreach ($discoveredBase as $row)
			{
				$id = (int)($row['ID'] ?? 0);
				$realId = (int)($row['REAL_OBJECT_ID'] ?? 0);
				if ($id > 0)
				{
					$candidateObjectIds[$id] = $id;
				}
				if ($realId > 0)
				{
					$candidateObjectIds[$realId] = $realId;
					if (isset($realFileIds[$id]))
					{
						$realFileIds[$realId] = $realId;
					}
					if (isset($linkTargetIds[$id]))
					{
						$linkTargetIds[$realId] = $realId;
					}
				}
			}
			$extraRealIds = array_values(array_diff(array_keys($candidateObjectIds), $baseIds));
			if ($extraRealIds !== [])
			{
				sort($extraRealIds, SORT_NUMERIC);
				$discoveredExtra = self::discoverRowsForFreshRead(
					ObjectTable::query()
						->setSelect(['ID', 'REAL_OBJECT_ID', 'TYPE'])
						->whereIn('ID', $extraRealIds)
						->setOrder(['ID' => 'ASC']),
				);
				if ($discoveredExtra === null)
				{
					self::$preLockedObjects = [];
					try
					{
						return $callback();
					}
					finally
					{
						self::$preLockedObjects = null;
					}
				}
				$discoveredBase = array_merge($discoveredBase, $discoveredExtra);
			}
			foreach ($discoveredBase as $row)
			{
				$id = (int)($row['ID'] ?? 0);
				$type = (int)($row['TYPE'] ?? 0);
				if ($id > 0 && $type === ObjectTable::TYPE_FILE)
				{
					$realFileIds[$id] = $id;
					$realId = (int)($row['REAL_OBJECT_ID'] ?? 0);
					if ($realId > 0)
					{
						$realFileIds[$realId] = $realId;
					}
				}
				if (isset($linkTargetIds[$id]) && $type === ObjectTable::TYPE_FOLDER)
				{
					$hasFolderLinkTarget = true;
				}
			}
		}

		$folderSubtreePathTargetIds = $linkTargetIds;
		if ($hasFolderLinkTarget && $realFileIds !== [] && $linkTargetIds !== [])
		{
			$discoveredFiles = self::discoverRowsForFreshRead(
				ObjectTable::query()
					->setSelect(['ID', 'REAL_OBJECT_ID'])
					->where('TYPE', ObjectTable::TYPE_FILE)
					->where(
						Query::filter()
							->logic('or')
							->whereIn('ID', array_values($realFileIds))
							->whereIn('REAL_OBJECT_ID', array_values($realFileIds)),
					)
					->whereIn('PATH_CHILD.PARENT_ID', array_values($linkTargetIds))
					->setOrder(['ID' => 'ASC']),
			);
			if ($discoveredFiles === null)
			{
				self::$preLockedObjects = [];
				try
				{
					return $callback();
				}
				finally
				{
					self::$preLockedObjects = null;
				}
			}
			foreach ($discoveredFiles as $row)
			{
				$id = (int)($row['ID'] ?? 0);
				$realId = (int)($row['REAL_OBJECT_ID'] ?? 0);
				if ($id > 0)
				{
					$candidateObjectIds[$id] = $id;
					$folderSubtreePathTargetIds[$id] = $id;
				}
				if ($realId > 0)
				{
					$candidateObjectIds[$realId] = $realId;
				}
			}
		}

		$discoveredPaths = [];
		$pathTargetIds = $includeObjectPaths
			? array_values($candidateObjectIds)
			: ($hasFolderLinkTarget ? array_values($folderSubtreePathTargetIds) : []);
		if ($pathTargetIds !== [])
		{
			sort($pathTargetIds, SORT_NUMERIC);
			$discoveredPaths = self::discoverRowsForFreshRead(
				ObjectPathTable::query()
					->setSelect(['OBJECT_ID', 'PARENT_ID', 'DEPTH_LEVEL'])
					->whereIn('OBJECT_ID', $pathTargetIds)
					->setOrder(['OBJECT_ID' => 'ASC', 'PARENT_ID' => 'ASC']),
			);
			if ($discoveredPaths === null)
			{
				self::$preLockedObjects = [];
				try
				{
					return $callback();
				}
				finally
				{
					self::$preLockedObjects = null;
				}
			}
			foreach ($discoveredPaths as $row)
			{
				$objectId = (int)($row['OBJECT_ID'] ?? 0);
				$parentId = (int)($row['PARENT_ID'] ?? 0);
				if ($objectId > 0)
				{
					$candidateObjectIds[$objectId] = $objectId;
				}
				if ($parentId > 0)
				{
					$candidateObjectIds[$parentId] = $parentId;
				}
			}
		}

		$orderedIds = self::orderObjectIdsTopologically($candidateObjectIds, $discoveredPaths);
		$lockedRows = self::lockObjectsForShare($orderedIds, ['*']);
		$preLocked = [];
		foreach ($lockedRows as $row)
		{
			$preLocked[(int)$row['ID']] = $row;
		}
		self::$preLockedObjects = $preLocked;
		try
		{
			return $callback();
		}
		finally
		{
			self::$preLockedObjects = null;
		}
	}

	/**
	 * Discovers candidate IDs without acquiring shared locks before b_disk_object.
	 * Reads both the primary connection (for uncommitted caller rows) and a separate
	 * non-transactional master connection (for rows committed after an older RR snapshot).
	 */
	public static function discoverRowsForFreshRead(Query $query): ?array
	{
		$sql = $query->getQuery();
		if (
			preg_match('/^\s*SELECT\b/i', $sql) !== 1
			|| preg_match('/\b(?:FOR\s+(?:SHARE|UPDATE)|LOCK\s+IN\s+SHARE\s+MODE)\b/i', $sql) === 1
		)
		{
			throw new \InvalidArgumentException('Discovery queries must be non-locking SELECT statements.');
		}
		if (!self::shouldBypassRepeatableRead())
		{
			return $query->fetchAll();
		}

		$primary = Application::getConnection();
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$ownRows = $primary->query($sql)->fetchAll();
			$discovery = self::getSourceDiscoveryConnection($primary);
			$committedRows = $discovery->query($sql)->fetchAll();

			return array_merge($ownRows, $committedRows);
		}
		catch (\Throwable)
		{
			if (self::$discoveryConnection !== null)
			{
				try
				{
					self::$discoveryConnection->disconnect();
				}
				catch (\Throwable)
				{
				}
				self::$discoveryConnection = null;
				self::$discoveryPrimaryConnection = null;
			}

			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function getSourceDiscoveryConnection(Connection $primary): Connection
	{
		$pool = Application::getInstance()->getConnectionPool();
		if (
			self::$discoveryConnection !== null
			&& self::$discoveryPrimaryConnection === $primary
			&& $pool->getConnection(self::SOURCE_DISCOVERY_CONNECTION_NAME) === self::$discoveryConnection
			&& self::$discoveryConnection->isConnected()
			&& self::$discoveryConnection->getResource() !== $primary->getResource()
			&& !self::hasOpenTransaction(self::$discoveryConnection)
		)
		{
			return self::$discoveryConnection;
		}
		if (self::$discoveryConnection !== null)
		{
			try
			{
				self::$discoveryConnection->disconnect();
			}
			catch (\Throwable)
			{
			}
			self::$discoveryConnection = null;
			self::$discoveryPrimaryConnection = null;
		}

		if ($primary->getType() === 'pgsql')
		{
			$config = $primary->getConfiguration();
			$charset = trim((string)($config['charset'] ?? 'utf8'));
			$parameters = [
				'charset' => ($charset !== '' ? $charset : 'utf8')
					. ' --application_name=' . self::SOURCE_DISCOVERY_CONNECTION_NAME,
			];
		}
		else
		{
			$parameters = ['options' => 0, 'persistent' => false];
		}

		$discovery = $pool->cloneConnection(
			\Bitrix\Main\Data\ConnectionPool::DEFAULT_CONNECTION_NAME,
			self::SOURCE_DISCOVERY_CONNECTION_NAME,
			$parameters,
		);
		if (!$discovery instanceof Connection)
		{
			throw new \RuntimeException('Could not clone the source discovery connection.');
		}
		$discovery->connect();
		if (
			$discovery === $primary
			|| !$discovery->isConnected()
			|| $discovery->getResource() === $primary->getResource()
			|| self::hasOpenTransaction($discovery)
		)
		{
			try
			{
				$discovery->disconnect();
			}
			catch (\Throwable)
			{
			}
			throw new \RuntimeException('Source discovery connection must own an independent non-transactional resource.');
		}

		self::$discoveryConnection = $discovery;
		self::$discoveryPrimaryConnection = $primary;

		return $discovery;
	}

	public static function shouldBypassRepeatableRead(): bool
	{
		return self::hasOpenTransaction() && !self::hasFreshDocumentTransaction();
	}

	/** Only a transaction opened after the document lookup has a fresh source snapshot. */
	public static function hasFreshDocumentTransaction(?Connection $connection = null): bool
	{
		$connection ??= Application::getConnection();
		return isset(self::$freshDocumentTransactions[spl_object_id($connection)])
			&& self::hasOpenTransaction($connection)
			&& self::$freshDocumentTransactions[spl_object_id($connection)] === $connection->getResource();
	}

	/**
	 * The core keeps its nesting level private, so the state of an external transaction is only
	 * readable through reflection. This is the single place in Vibeoffice that does it.
	 */
	public static function hasOpenTransaction(?Connection $connection = null): bool
	{
		$connection ??= Application::getConnection();
		$reflection = new \ReflectionObject($connection);
		do
		{
			if ($reflection->hasProperty('transactionLevel'))
			{
				return (int)$reflection->getProperty('transactionLevel')->getValue($connection) > 0;
			}
			$reflection = $reflection->getParentClass();
		}
		while ($reflection !== false);

		throw new \LogicException('Cannot determine the Vibeoffice connection transaction state.');
	}

	/** True when the connection holds any Vibeoffice named lock, a document or a scope one. */
	public static function holdsAnyLock(?Connection $connection = null): bool
	{
		$prefix = self::lockId($connection ?? Application::getConnection(), '');
		foreach (array_keys(self::$heldLocks) as $lockId)
		{
			if (str_starts_with((string)$lockId, $prefix))
			{
				return true;
			}
		}

		return false;
	}

	public static function isDocumentLocked(string $hostDocKey): bool
	{
		$lockId = self::lockId(Application::getConnection(), self::getDocumentLockName($hostDocKey));

		return isset(self::$heldLocks[$lockId]);
	}

	/**
	 * Takes the document lock and registers it, so the guards asking isDocumentLocked() see it, but
	 * opens no transaction: the caller may need to remove a blob, which is irreversible.
	 * Returns false when the lock belongs to somebody else.
	 */
	public static function runUnderDocumentLock(string $hostDocKey, callable $work, int $timeout = 0): bool
	{
		$connection = Application::getConnection();
		$lockName = self::getDocumentLockName($hostDocKey);
		if (!self::acquireLock($connection, $lockName, $timeout))
		{
			return false;
		}

		try
		{
			$work();
		}
		finally
		{
			self::releaseLock($connection, $lockName);
		}

		return true;
	}

	/** The optional source preserves a shared local hash across a user fork, including legacy mode. */
	public function bindNewGeneration(DocumentSession $session, ?DocumentSession $source = null): Result
	{
		$file = File::loadById((int)$session->getObjectId());
		if (!$file || !$session->getId())
		{
			return $this->failure('Vibeoffice source file was not found.', 'vibeoffice_source_not_found');
		}

		try
		{
			$scope = HostDocumentKey::createScope($session, $file);
		}
		catch (\Throwable)
		{
			return $this->failure('Invalid Vibeoffice document scope.', 'vibeoffice_scope_invalid');
		}

		return $this->runLocked(
			'disk_vo_scope_' . md5(HostDocumentKey::scopeIdentity($scope)),
			function () use ($session, $source, $scope): Result {
				$file = $this->loadLockedFile($scope['OBJECT_ID']);
				if (!$file)
				{
					return $this->failure('Vibeoffice source file was not found.', 'vibeoffice_source_not_found');
				}

				$row = self::fetchForUpdate(DocumentSessionTable::query()
					->setSelect(['*'])->where('ID', (int)$session->getId()));
				$session = $row ? DocumentSession::buildFromArray($row) : null;
				if (!$file || !$session || HostDocumentKey::createScope($session, $file) !== $scope)
				{
					return $this->failure('Vibeoffice document scope changed.', 'vibeoffice_scope_invalid');
				}

				if (!$this->hasValidExternalLink($session, $file))
				{
					return $this->failure('Invalid Vibeoffice external link.', 'vibeoffice_scope_invalid');
				}

				$metadata = DocumentSessionManager::extractVoMetadata($session);
				$pinnedKey = $metadata[HostDocumentKey::CONTEXT_KEY] ?? null;
				if (is_string($pinnedKey) && $pinnedKey !== '')
				{
					$state = $this->findStateForUpdate($pinnedKey);
					if (!$state || (int)($state['EDIT_SCOPE_VERSION'] ?? 0) !== 0
						|| !$this->matchesScope($state, $scope))
					{
						return $this->failure('Invalid Vibeoffice document binding.', 'vibeoffice_binding_invalid');
					}

					return $this->refreshBinding($session, $state);
				}
				if ($session->isEdit() && !$session->isVersion())
				{
					return $this->sharedBusy();
				}

				$content = $this->readContent($session, $file);
				if ($content === null)
				{
					return $this->failure('Vibeoffice source version was not found.', 'vibeoffice_source_not_found');
				}

				$generation = HostDocumentKey::contentGeneration(
					$scope,
					$content['EXPECTED_FILE_ID'],
					$content['EXPECTED_CONTENT_VERSION'],
				);
				$mode = HostDocumentKey::MODE_LEGACY;
				$key = $session->getExternalHash();
				if ($source !== null)
				{
					if (
						$source->getExternalHash() !== $session->getExternalHash()
						|| HostDocumentKey::createScope($source, $file) !== $scope
					)
					{
						return $this->failure('Invalid Vibeoffice fork source.', 'vibeoffice_binding_invalid');
					}

					$key = HostDocumentKey::resolve($source);
					$mode = HostDocumentKey::isStable($key) ? HostDocumentKey::MODE_STABLE : $mode;
				}
				elseif (($this->configuration ?? new Configuration())->isStableDocumentKeyEnabled())
				{
					$mode = HostDocumentKey::MODE_STABLE;
					$state = $this->findLatestStable($scope);
					if ($state && !HostDocumentKey::isIsolatedViewState($state)
						&& $this->matchesContent($state, $content) && !(int)$state['CONFLICTED'])
					{
						$key = $state['HOST_DOC_KEY'];
					}
					else
					{
						if ($session->isEdit())
						{
							$generation = hash('sha256', $generation . ':' . UuidGenerator::generateV4());
						}
						$key = HostDocumentKey::create($scope, $generation);
					}
				}

				$state = $this->findStateForUpdate($key);
				if ($state !== null && !$this->matchesScope($state, $scope))
				{
					return $this->failure('Invalid Vibeoffice document binding.', 'vibeoffice_binding_invalid');
				}
				$reusedState = $state !== null;
				if ($state === null)
				{
					if ($source !== null && $session->isEdit() && $this->getPlatformNamespace()->hasSwitched())
					{
						return $this->failure('Vibeoffice platform changed.', 'vibeoffice_namespace_changed');
					}

					if ($source !== null && $mode === HostDocumentKey::MODE_STABLE)
					{
						return $this->failure('Vibeoffice fork state was not found.', 'vibeoffice_binding_invalid');
					}

					$add = Models\DocumentStateTable::add($scope + $content + [
						'HOST_DOC_KEY' => $key,
						'NAMESPACE' => $this->getPlatformNamespace()->current() ?? '',
						'KEY_MODE' => $mode,
						'CONTENT_GENERATION' => $generation,
					]);
					if (!$add->isSuccess())
					{
						return (new Result())->addErrors($add->getErrors());
					}
					$state = $this->findStateForUpdate($key);
				}

				$metadata = [HostDocumentKey::CONTEXT_KEY => $key];
				if (!$session->isVersion())
				{
					$metadata[DocumentSessionManager::CONTEXT_VO_CONTENT_VERSION_KEY] =
						$content['EXPECTED_CONTENT_VERSION'];
					$metadata['contentFileId'] = $content['EXPECTED_FILE_ID'];
					$metadata[DocumentSessionManager::CONTEXT_VO_SAVED_VERSION_ID_KEY] =
						DocumentSessionManager::getLatestSavedVersionId((int)$file->getRealObjectId());
				}
				if (!(new DocumentSessionManager())->mergeVoMetadataLocked(
					$session, static fn(array $vo): array => array_merge($vo, $metadata),
				))
				{
					return $this->failure('Could not pin the Vibeoffice document key.', 'vibeoffice_binding_failed');
				}

				$session = DocumentSession::loadById((int)$session->getId());

				return $reusedState ? $this->refreshBinding($session, $state) : $this->boundResult($session, $state);
			},
		);
	}

	/** Create and pin an isolated generation atomically. Live EDIT requires shared admission. */
	public function createSession(
		callable $factory,
		?DocumentSession $source = null,
		?array $creationScope = null,
	): Result
	{
		if ($creationScope === null)
		{
			return $this->runTransaction(function () use ($factory, $source): Result {
				$session = $factory();
				if (!$session instanceof DocumentSession)
				{
					return $this->failure('Could not create a Vibeoffice session.', 'vibeoffice_session_failed');
				}

				return $this->bindNewGeneration($session, $source);
			});
		}
		if ((int)($creationScope['OBJECT_ID'] ?? 0) <= 0
			|| ($creationScope['SESSION_TYPE'] ?? null) !== DocumentSession::TYPE_EDIT
			|| ($creationScope['VERSION_ID'] ?? null) !== 0
			|| !is_int($creationScope['EXTERNAL_LINK_ID'] ?? null) || $creationScope['EXTERNAL_LINK_ID'] < 0)
		{
			return $this->failure('Invalid Vibeoffice creation scope.', 'vibeoffice_scope_invalid');
		}

		return $this->runLocked(
			'disk_vo_scope_' . md5(HostDocumentKey::scopeIdentity($creationScope)),
			fn(): Result => $this->loadLockedFile($creationScope['OBJECT_ID'])
				? $this->sharedBusy()
				: $this->failure('Vibeoffice source file was not found.', 'vibeoffice_source_not_found'),
		);
	}

	public function ensureSessionState(DocumentSession $session): Result
	{
		return $this->resolvePinnedState($session) ?? $this->bindNewGeneration($session, $session);
	}

	public function isCurrentGeneration(DocumentSession $session, File $freshFile): bool
	{
		$viewKind = DocumentSessionManager::extractVoMetadata($session)['viewKey'] ?? null;
		if ($session->isVersion() && $viewKind === null)
		{
			return true;
		}

		$state = $this->getByKey(HostDocumentKey::resolve($session));
		if ($viewKind !== null)
		{
			if (!$state || !$this->isViewNamespaceCurrent($state)
				|| ($viewKind === 'edit') !== (SharedSessionScope::version($state) === 1)
				|| (int)$state['VERSION_ID'] !== (int)$session->getVersionId()
				|| (int)$state['OBJECT_ID'] !== (int)$session->getObjectId())
			{
				return false;
			}
			$content = $this->readContent($session, $freshFile);
			return $content !== null && (int)$state['EDIT_FENCE_STATE'] !== 2 && !(int)$state['CONFLICTED']
				&& $this->matchesContent($state, $content);
		}
		if ($session->isEdit() && ($state ? !$this->isInCurrentNamespace($state) : $this->getPlatformNamespace()->hasSwitched()))
		{
			return false;
		}
		if ($state)
		{
			return (int)($state['EDIT_FENCE_STATE'] ?? 0) !== 2 && !(int)$state['CONFLICTED']
				&& $this->matchesContent($state, $this->liveContent($freshFile));
		}

		return !$session->isView() || !$session->isOutdatedByFileContent();
	}

	/** A retired shared generation can identify the predecessor for a fresh admission. */
	public function matchesRetiredEditingSource(array $state, DocumentSession $session, File $file): bool
	{
		return (int)$state['EDIT_FENCE_STATE'] === 2
			&& $this->matchesSharedEditingSource($state, $session, $file)
			&& $this->matchesContent($state, $this->liveContent($file));
	}

	private function matchesSharedEditingSource(array $state, DocumentSession $session, File $file): bool
	{
		return (int)$state['CONFLICTED'] === 0
			&& (int)$state['OBJECT_ID'] === (int)$session->getObjectId()
			&& (int)$file->getId() === (int)$state['OBJECT_ID'] && !$file->isLink()
			&& HostDocumentKey::matchesSharedEditScope($state, HostDocumentKey::resolve($session))
			&& $this->isInCurrentNamespace($state);
	}

	public function isViewNamespaceCurrent(array $state): bool
	{
		// A viewer must not serve a named platform when its current configuration is missing.
		return in_array($state['NAMESPACE'], $this->currentNamespaceValues() ?? [''], true);
	}

	/** Called under the document lock, after taking the already pinned local session row. */
	public function isCurrentOpenGeneration(DocumentSession $session): bool
	{
		if (isset(DocumentSessionManager::extractVoMetadata($session)['viewKey']))
		{
			$file = $this->loadLockedFile((int)$session->getObjectId());
			return $file !== null && $this->isCurrentGeneration($session, $file);
		}
		if ($session->isVersion())
		{
			return true;
		}

		$key = DocumentSessionManager::extractVoMetadata($session)[HostDocumentKey::CONTEXT_KEY] ?? null;
		if (!is_string($key) || $key === '')
		{
			return false;
		}

		// The current file read sees replacements committed after the transaction's snapshot.
		// Keep the session-before-file order of permanent deletion and leave the state row to maintenance.
		$file = $this->loadLockedFile((int)$session->getObjectId());
		if (!$file)
		{
			return false;
		}
		$state = $this->getByKey($key);

		return $state !== null && (int)($state['EDIT_FENCE_STATE'] ?? 0) !== 2 && !(int)$state['CONFLICTED']
			&& $this->matchesContent($state, $this->liveContent($file));
	}

	/**
	 * A pinned key never changes, so a repeated open reads its state without the scope lock.
	 * Any doubt returns null: the locked path rechecks the binding.
	 */
	private function resolvePinnedState(DocumentSession $session): ?Result
	{
		$pinnedKey = DocumentSessionManager::extractVoMetadata($session)[HostDocumentKey::CONTEXT_KEY] ?? null;
		if (!is_string($pinnedKey) || $pinnedKey === '' || !$session->getId())
		{
			return null;
		}

		$file = File::loadById((int)$session->getObjectId());
		if (!$file)
		{
			return null;
		}

		$state = $this->getByKey($pinnedKey);
		$scopeVersion = (int)($state['EDIT_SCOPE_VERSION'] ?? 0);
		if ($state && !in_array($scopeVersion, [0, 1], true))
		{
			return $this->failure('Unknown editing scope version.', 'vibeoffice_binding_invalid');
		}
		try
		{
			$scope = HostDocumentKey::createScope($session, $file, $scopeVersion);
		}
		catch (\Throwable)
		{
			return null;
		}

		if ($state && isset(DocumentSessionManager::extractVoMetadata($session)['viewKey'])
			&& HostDocumentKey::isIsolatedViewState($state))
		{
			$scope['EXTERNAL_LINK_ID'] = 0;
		}
		if (!$state || !$this->matchesScope($state, $scope) || !$this->hasValidExternalLink($session, $file))
		{
			return null;
		}

		return $this->boundResult($session, $state);
	}

	private static function queryForUpdate(Query $query): \Bitrix\Main\DB\Result
	{
		return Application::getConnection()->query($query->getQuery() . ' FOR UPDATE');
	}

	private function findLatestStable(array $scope): ?array
	{
		$query = Models\DocumentStateTable::query()->setSelect(SharedEditingSchema::documentFields());
		foreach ($scope as $field => $value)
		{
			$query->where($field, $value);
		}

		$namespaces = $this->getPlatformNamespace()->documentValues();
		if ($namespaces !== null)
		{
			$query->whereIn('NAMESPACE', $namespaces);
		}

		$query
			->where('KEY_MODE', HostDocumentKey::MODE_STABLE)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1);

		return self::fetchForUpdate($query);
	}

	private function findStateForUpdate(string $key): ?array
	{
		$query = Models\DocumentStateTable::query()
			->setSelect(SharedEditingSchema::documentFields())
			->where('HOST_DOC_KEY', $key)
		;

		return self::fetchForUpdate($query);
	}

	private function matchesScope(array $state, array $scope): bool
	{
		foreach ($scope as $field => $value)
		{
			if ((int)$state[$field] !== $value)
			{
				return false;
			}
		}

		return true;
	}

	private function matchesContent(array $state, array $content): bool
	{
		return (int)$state['EXPECTED_FILE_ID'] === $content['EXPECTED_FILE_ID']
			&& (int)$state['EXPECTED_CONTENT_VERSION'] === $content['EXPECTED_CONTENT_VERSION']
			&& ((int)$state['SESSION_TYPE'] === DocumentSession::TYPE_VIEW || (string)$state['EXPECTED_ETAG'] === $content['EXPECTED_ETAG']);
	}

	private function readContent(DocumentSession $session, File $file): ?array
	{
		if (!$session->isVersion())
		{
			return $this->liveContent($file);
		}

		$version = Version::loadById((int)$session->getVersionId());
		if (!$version || (int)$version->getObjectId() !== (int)$file->getRealObjectId())
		{
			return null;
		}

		return [
			'EXPECTED_FILE_ID' => (int)$version->getFileId(),
			'EXPECTED_CONTENT_VERSION' => (int)$version->getGlobalContentVersion(),
			'EXPECTED_ETAG' => '',
		];
	}

	private function liveContent(File $file): array
	{
		return [
			'EXPECTED_FILE_ID' => (int)$file->getFileId(),
			'EXPECTED_CONTENT_VERSION' => (int)$file->getGlobalContentVersion(),
			'EXPECTED_ETAG' => (string)$file->getEtag(),
		];
	}

	public static function externalLinkMatchesFile(ExternalLink $link, File $file, bool $exactFolderChild = false): bool
	{
		if (self::shouldBypassRepeatableRead())
		{
			return self::externalLinkMatchesFileFresh($link, $file, $exactFolderChild);
		}

		return self::externalLinkMatchesFileWithoutLocks($link, $file, $exactFolderChild);
	}

	/**
	 * Plain reads without row locks. Fits a caller that already holds the file FOR UPDATE: a folder move locks
	 * the folder before its files, so share locks on the folders taken after the file could deadlock with it.
	 */
	private static function externalLinkMatchesFileWithoutLocks(ExternalLink $link, File $file, bool $exactFolderChild = false): bool
	{
		if ($file->isDeleted())
		{
			return false;
		}
		$realObjectId = (int)$file->getRealObjectId();
		if ((int)$link->getObjectId() === $realObjectId && (int)$file->getId() === $realObjectId)
		{
			return true;
		}
		$row = ObjectTable::query()->setSelect(['*'])->where('ID', (int)$link->getObjectId())->fetch();
		$source = $row ? \Bitrix\Disk\BaseObject::buildFromArray($row) : null;
		if (!$source || $source->isDeleted())
		{
			return false;
		}
		if ($source instanceof File)
		{
			return (int)$source->getRealObjectId() === $realObjectId;
		}
		if (!$source instanceof Folder)
		{
			return false;
		}

		// Match the live visible file or alias within the shared folder's subtree.
		$children = ObjectTable::query()->setSelect(['ID', 'SOURCE_DEPTH' => 'PATH_CHILD.DEPTH_LEVEL'])
			->where('REAL_OBJECT_ID', $realObjectId)->where('TYPE', ObjectTable::TYPE_FILE)
			->where('DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->where('PATH_CHILD.PARENT_ID', (int)$source->getRealObjectId());
		if ($exactFolderChild)
		{
			$children->where('ID', $file->getId());
		}
		foreach ($children->fetchAll() as $row)
		{
			$ancestors = ObjectPathTable::query()->setSelect(['PARENT_ID', 'DELETED_TYPE' => 'PARENT.DELETED_TYPE'])
				->registerRuntimeField((new \Bitrix\Main\ORM\Fields\Relations\Reference(
					'PARENT', ObjectTable::class,
					\Bitrix\Main\ORM\Query\Join::on('this.PARENT_ID', 'ref.ID'),
				))->configureJoinType('INNER'))
				->where('OBJECT_ID', (int)$row['ID'])
				->where('DEPTH_LEVEL', '<=', (int)$row['SOURCE_DEPTH'])
				->fetchAll()
			;
			$alive = true;
			foreach ($ancestors as $ancestor)
			{
				if ((int)$ancestor['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE)
				{
					$alive = false;
					break;
				}
			}
			if ($alive && count($ancestors) === (int)$row['SOURCE_DEPTH'] + 1) { return true; }
		}
		return false;
	}

	private static function externalLinkMatchesFileFresh(ExternalLink $link, File $file, bool $exactFolderChild): bool
	{
		$fileId = (int)$file->getId();
		$realFileId = (int)($file->getRealObjectId() ?: $fileId);
		$linkObjectId = (int)$link->getObjectId();
		if ($fileId <= 0 || $realFileId <= 0 || $linkObjectId <= 0)
		{
			return false;
		}
		$baseIds = array_values(array_unique([$fileId, $realFileId, $linkObjectId]));
		sort($baseIds, SORT_NUMERIC);
		$discoveredBase = self::discoverRowsForFreshRead(
			ObjectTable::query()
				->setSelect(['ID', 'REAL_OBJECT_ID', 'TYPE'])
				->whereIn('ID', $baseIds)
				->setOrder(['ID' => 'ASC']),
		);
		if ($discoveredBase === null)
		{
			return false;
		}
		$realFileIds = [$fileId => $fileId, $realFileId => $realFileId];
		$sourceIds = [$linkObjectId => $linkObjectId];
		$candidateObjectIds = [];
		foreach ($baseIds as $id)
		{
			$candidateObjectIds[$id] = $id;
		}
		foreach ($discoveredBase as $row)
		{
			$id = (int)($row['ID'] ?? 0);
			$realId = (int)($row['REAL_OBJECT_ID'] ?? 0);
			if ($id > 0)
			{
				$candidateObjectIds[$id] = $id;
			}
			if ($realId > 0)
			{
				$candidateObjectIds[$realId] = $realId;
				if ($id === $fileId || $id === $realFileId)
				{
					$realFileIds[$realId] = $realId;
				}
				if ($id === $linkObjectId)
				{
					$sourceIds[$realId] = $realId;
				}
			}
		}
		$extraRealIds = array_values(array_diff(array_keys($candidateObjectIds), $baseIds));
		if ($extraRealIds !== [])
		{
			sort($extraRealIds, SORT_NUMERIC);
			$discoveredExtraBase = self::discoverRowsForFreshRead(
				ObjectTable::query()
					->setSelect(['ID', 'REAL_OBJECT_ID', 'TYPE'])
					->whereIn('ID', $extraRealIds)
					->setOrder(['ID' => 'ASC']),
			);
			if ($discoveredExtraBase === null)
			{
				return false;
			}
			$discoveredBase = array_merge($discoveredBase, $discoveredExtraBase);
		}
		$hasFolderSource = false;
		foreach ($discoveredBase as $row)
		{
			$id = (int)($row['ID'] ?? 0);
			if (isset($sourceIds[$id]) && (int)($row['TYPE'] ?? 0) === ObjectTable::TYPE_FOLDER)
			{
				$hasFolderSource = true;
				break;
			}
		}
		$discoveredPaths = [];
		if ($hasFolderSource)
		{
			$discoveredFiles = self::discoverRowsForFreshRead(
				ObjectTable::query()
					->setSelect(['ID', 'REAL_OBJECT_ID'])
					->where('TYPE', ObjectTable::TYPE_FILE)
					->where(
						Query::filter()
							->logic('or')
							->whereIn('ID', array_values($realFileIds))
							->whereIn('REAL_OBJECT_ID', array_values($realFileIds)),
					)
					->whereIn('PATH_CHILD.PARENT_ID', array_values($sourceIds))
					->setOrder(['ID' => 'ASC']),
			);
			if ($discoveredFiles === null)
			{
				return false;
			}
			$pathTargetIds = $sourceIds;
			foreach ($discoveredFiles as $row)
			{
				$id = (int)($row['ID'] ?? 0);
				$realId = (int)($row['REAL_OBJECT_ID'] ?? 0);
				if ($id > 0)
				{
					$candidateObjectIds[$id] = $id;
					$pathTargetIds[$id] = $id;
				}
				if ($realId > 0)
				{
					$candidateObjectIds[$realId] = $realId;
				}
			}
			ksort($pathTargetIds, SORT_NUMERIC);
			$discoveredPaths = self::discoverRowsForFreshRead(
				ObjectPathTable::query()
					->setSelect(['OBJECT_ID', 'PARENT_ID', 'DEPTH_LEVEL'])
					->whereIn('OBJECT_ID', array_values($pathTargetIds))
					->setOrder(['OBJECT_ID' => 'ASC', 'PARENT_ID' => 'ASC']),
			);
			if ($discoveredPaths === null)
			{
				return false;
			}
			foreach ($discoveredPaths as $row)
			{
				$objectId = (int)($row['OBJECT_ID'] ?? 0);
				$parentId = (int)($row['PARENT_ID'] ?? 0);
				if ($objectId > 0)
				{
					$candidateObjectIds[$objectId] = $objectId;
				}
				if ($parentId > 0)
				{
					$candidateObjectIds[$parentId] = $parentId;
				}
			}
		}
		$orderedObjectIds = self::orderObjectIdsTopologically($candidateObjectIds, $discoveredPaths);
		$lockedObjects = [];
		foreach (self::lockObjectsForShare($orderedObjectIds, ['*']) as $objectRow)
		{
			$lockedObjects[(int)$objectRow['ID']] = $objectRow;
		}

		$fileRow = $lockedObjects[$fileId] ?? null;
		$lockedFile = $fileRow ? \Bitrix\Disk\BaseObject::buildFromArray($fileRow) : null;
		if (!$lockedFile instanceof File || $lockedFile->isDeleted())
		{
			return false;
		}
		if ($lockedFile->isLink())
		{
			$realRow = $lockedObjects[(int)$lockedFile->getRealObjectId()] ?? null;
			$realFile = $realRow ? \Bitrix\Disk\BaseObject::buildFromArray($realRow) : null;
			if (!$realFile instanceof File || $realFile->isDeleted() || $realFile->isLink())
			{
				return false;
			}
		}
		$realObjectId = (int)($lockedFile->getRealObjectId() ?: $lockedFile->getId());
		if ($linkObjectId === $realObjectId && $fileId === $realObjectId)
		{
			return true;
		}
		$sourceRow = $lockedObjects[$linkObjectId] ?? null;
		$source = $sourceRow ? \Bitrix\Disk\BaseObject::buildFromArray($sourceRow) : null;
		if (!$source || $source->isDeleted())
		{
			return false;
		}
		if ($source instanceof File)
		{
			if ($source->isLink())
			{
				$sourceRealRow = $lockedObjects[(int)$source->getRealObjectId()] ?? null;
				$sourceReal = $sourceRealRow ? \Bitrix\Disk\BaseObject::buildFromArray($sourceRealRow) : null;
				if (!$sourceReal instanceof File || $sourceReal->isDeleted() || $sourceReal->isLink())
				{
					return false;
				}
			}

			return (int)($source->getRealObjectId() ?: $source->getId()) === $realObjectId;
		}
		if (!$source instanceof Folder || !$hasFolderSource)
		{
			return false;
		}
		$sourceId = (int)($source->getRealObjectId() ?: $source->getId());
		if (!isset($lockedObjects[$sourceId]) || (int)$lockedObjects[$sourceId]['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE)
		{
			return false;
		}
		$validCandidateIds = [];
		foreach ($lockedObjects as $candidateId => $row)
		{
			if (
				(!$exactFolderChild || $candidateId === $fileId)
				&& (int)$row['TYPE'] === ObjectTable::TYPE_FILE
				&& (int)$row['DELETED_TYPE'] === ObjectTable::DELETED_TYPE_NONE
				&& (int)($row['REAL_OBJECT_ID'] ?: $row['ID']) === $realObjectId
			)
			{
				$validCandidateIds[] = $candidateId;
			}
		}
		if ($validCandidateIds === [])
		{
			return false;
		}

		$candidatePaths = self::fetchAllForShare(
			ObjectPathTable::query()
				->setSelect(['OBJECT_ID', 'DEPTH_LEVEL'])
				->where('PARENT_ID', $sourceId)
				->whereIn('OBJECT_ID', $validCandidateIds)
				->setOrder(['OBJECT_ID' => 'ASC']),
		);
		foreach ($candidatePaths as $candidatePath)
		{
			$candidateId = (int)$candidatePath['OBJECT_ID'];
			$sourceDepth = (int)$candidatePath['DEPTH_LEVEL'];
			if ($sourceDepth < 0)
			{
				continue;
			}
			$ancestors = self::fetchAllForShare(
				ObjectPathTable::query()
					->setSelect(['PARENT_ID'])
					->where('OBJECT_ID', $candidateId)
					->where('DEPTH_LEVEL', '<=', $sourceDepth)
					->setOrder(['PARENT_ID' => 'ASC']),
			);
			$alive = true;
			foreach ($ancestors as $ancestor)
			{
				$parentId = (int)$ancestor['PARENT_ID'];
				if (!isset($lockedObjects[$parentId]))
				{
					return false;
				}
				if ((int)$lockedObjects[$parentId]['DELETED_TYPE'] !== ObjectTable::DELETED_TYPE_NONE)
				{
					$alive = false;
				}
			}
			if ($alive && count($ancestors) === $sourceDepth + 1)
			{
				return true;
			}
		}

		return false;
	}

	private function hasValidExternalLink(DocumentSession $session, File $file): bool
	{
		if (!$session->getExternalLinkId())
		{
			return true;
		}

		$link = ExternalLink::loadById($session->getExternalLinkId());
		if (!$link || (int)$link->getVersionId() !== (int)$session->getVersionId())
		{
			return false;
		}

		$realObjectId = (int)$file->getRealObjectId();
		// A link to the real object itself needs no extra load of the linked object.
		if ((int)$link->getObjectId() === $realObjectId && (int)$file->getId() === $realObjectId)
		{
			return true;
		}

		if ((int)$link->getObject()?->getRealObjectId() === $realObjectId)
		{
			return true;
		}

		// A folder link opens a file beneath it only in view mode through live folders; the file is already locked.
		return $session->isView() && self::externalLinkMatchesFileWithoutLocks($link, $file);
	}

	private function loadLockedFile(int $objectId): ?File
	{
		$query = \Bitrix\Disk\Internals\ObjectTable::query()->setSelect(['*'])->where('ID', $objectId);
		$row = self::fetchForUpdate($query);

		return $row ? File::buildFromArray($row) : null;
	}

	private function refreshBinding(DocumentSession $session, array $state): Result
	{
		$state['UPDATED_TIME'] = new DateTime();
		$update = Models\DocumentStateTable::update((int)$state['ID'], ['UPDATED_TIME' => $state['UPDATED_TIME']]);

		return $update->isSuccess()
			? $this->boundResult($session, $state)
			: (new Result())->addErrors($update->getErrors());
	}

	private function boundResult(DocumentSession $session, array $state): Result
	{
		return (new Result())->setData([
			'hostDocKey' => $state['HOST_DOC_KEY'],
			'state' => $state,
			'session' => $session,
		]);
	}

	private function runLocked(
		string $lockName,
		callable $mutation,
		bool $auditFileChanges = false,
		int $timeout = self::LOCK_TIMEOUT,
		?float $deadline = null,
		?callable $beforeTransaction = null,
	): Result
	{
		if ($deadline !== null)
		{
			return SqlDeadlineScope::run($deadline,
				fn(): Result => $this->runLocked($lockName, $mutation, $auditFileChanges, $timeout, null, $beforeTransaction));
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$connection = Application::getConnection();
			if (!self::acquireLock($connection, $lockName, $timeout))
			{
				return $this->failure('Could not lock the Vibeoffice document.', 'vibeoffice_lock_timeout');
			}

			try
			{
				if ($beforeTransaction !== null)
				{
					if (self::hasOpenTransaction($connection))
					{
						// A failed lookup must roll back only its own nested scope, not abort the caller.
						$prepared = $this->runTransaction(static function () use ($beforeTransaction): Result {
							$beforeTransaction();
							return new Result();
						});
						if (!$prepared->isSuccess())
						{
							return $prepared;
						}
					}
					else
					{
						$beforeTransaction();
					}
				}
				// Update lines shipped without the Disk audit (26.1300.0) have no AuditTransaction class.
				$auditable = $auditFileChanges && class_exists(AuditTransaction::class);

				if (!self::hasOpenTransaction($connection))
				{
					$callback = $mutation;
					$mutation = static function () use ($connection, $callback): Result {
						$id = spl_object_id($connection);
						$previous = self::$freshDocumentTransactions[$id] ?? null;
						self::$freshDocumentTransactions[$id] = $connection->getResource();
						try { return $callback(); }
						finally
						{
							if ($previous === null) { unset(self::$freshDocumentTransactions[$id]); }
							else { self::$freshDocumentTransactions[$id] = $previous; }
						}
					};
				}
				return $auditable ? $this->runAuditTransaction($mutation) : $this->runTransaction($mutation);
			}
			catch (\Throwable $exception)
			{
				$this->logStateException($exception);

				return $this->transactionFailure($exception);
			}
			finally
			{
				self::releaseLock($connection, $lockName);
			}
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private static function lockId(Connection $connection, string $lockName): string
	{
		return spl_object_id($connection) . ':' . $lockName;
	}

	/**
	 * Runs the work so that a document lock another request holds fails at once instead of being waited for. For a
	 * caller that must answer before a deadline and can leave the work to a later run.
	 */
	public static function withoutLockWait(callable $work): mixed
	{
		$previous = self::$lockWaitDisabled;
		self::$lockWaitDisabled = true;
		try
		{
			return $work();
		}
		finally
		{
			self::$lockWaitDisabled = $previous;
		}
	}

	/** A lock already held by this connection is only counted: the core does not nest a named lock. */
	private static function acquireLock(Connection $connection, string $lockName, int $timeout): bool
	{
		$lockId = self::lockId($connection, $lockName);
		if (!isset(self::$heldLocks[$lockId])
			&& !$connection->lock($lockName, self::$lockWaitDisabled ? 0 : $timeout))
		{
			return false;
		}
		self::$heldLocks[$lockId] = (self::$heldLocks[$lockId] ?? 0) + 1;

		return true;
	}

	private static function releaseLock(Connection $connection, string $lockName): void
	{
		$lockId = self::lockId($connection, $lockName);
		if (--self::$heldLocks[$lockId] === 0)
		{
			unset(self::$heldLocks[$lockId]);
			$connection->unlock($lockName);
		}
	}

	private function runAuditTransaction(callable $mutation): Result
	{
		$transaction = new AuditTransaction(Application::getConnection());
		try
		{
			$ownsRoot = $transaction->canStartRootTransaction();
			$mutationResult = null;
			$auditResult = $transaction->execute(
				static function () use ($mutation, &$mutationResult): AuditTransactionOutcome {
					$mutationResult = $mutation();

					return $mutationResult->isSuccess()
						? AuditTransactionOutcome::success($mutationResult)
						: AuditTransactionOutcome::failure($mutationResult);
				},
			);
			$result = $auditResult->getOutcome()->getValue();
			if ($auditResult->isSuccess() && $result instanceof Result)
			{
				return $result;
			}
			if ($auditResult->isRollbackConfirmed()
				&& $auditResult->getCallbackExceptions() === []
				&& $auditResult->getCompensationExceptions() === [])
			{
				// A nested write may request a rollback before the mutation can return its model errors.
				$failure = $result instanceof Result ? $result : ($ownsRoot ? $mutationResult : null);
				if ($failure instanceof Result && !$failure->isSuccess())
				{
					return $failure;
				}
			}

			throw new AuditTransactionException($auditResult);
		}
		catch (\Throwable $exception)
		{
			$this->logStateException($exception);

			return $this->transactionFailure($exception);
		}
	}

	private function runTransaction(callable $mutation): Result
	{
		$connection = Application::getConnection();
		$transactionStarted = false;
		try
		{
			$connection->startTransaction();
			$transactionStarted = true;
			$result = $mutation();
			if ($result->isSuccess())
			{
				$connection->commitTransaction();
			}
			else
			{
				self::rollbackOwnLevel($connection);
			}
			$transactionStarted = false;

			return $result;
		}
		catch (\Throwable $exception)
		{
			if ($transactionStarted)
			{
				self::rollbackOwnLevel($connection);
			}
			$this->logStateException($exception);

			return $this->transactionFailure($exception);
		}
	}

	/** The core undoes a nested level on its own and only then reports it by throwing. */
	private static function rollbackOwnLevel(Connection $connection): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}

	/**
	 * Keeps a rolled-back state mutation diagnosable: deadlocks and lock timeouts otherwise leave
	 * only the generic error. The record carries neither the document key nor a session hash.
	 */
	private function logStateException(\Throwable $exception): void
	{
		try
		{
			$this->diagnosticLogger->error('vibeoffice state', [
				'operation' => 'state',
				'code' => 'state_exception',
				'document_session_id' => null,
				'exception_class' => $exception::class,
			]);
		}
		catch (\Throwable)
		{
			// The diagnostic sink must not replace the state mutation result.
		}
	}

	private function documentNotFound(string $reason): Result
	{
		return $this->failure('Vibeoffice document was not found.', 'vibeoffice_document_not_found')
			->setData(['documentNotFoundReason' => $reason])
		;
	}

	private function transactionFailure(\Throwable $exception): Result
	{
		return DatabaseFailureResult::fromException(
			$exception, new Error('Could not persist Vibeoffice state.', 'vibeoffice_state_failed'),
		);
	}

	private function failure(string $message, string $code): Result
	{
		return (new Result())->addError(new Error($message, $code));
	}

	/** The signed sender keeps the busy refusal in its journal, so the blocking debt is named in it. */
	private function busyProof(string $message, array $debt): Result
	{
		return (new Result())->addError(new Error($message, 'vibeoffice_terminal_proof_busy', ['terminalDebt' => $debt]));
	}
}
