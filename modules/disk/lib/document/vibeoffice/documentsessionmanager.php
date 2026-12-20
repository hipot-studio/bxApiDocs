<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionContext;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\OnlyOffice\Editor\ConfigBuilder;
use Bitrix\Disk\Document\SessionManager;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internals\FileTable;
use Bitrix\Disk\Internals\VersionTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Fields\ExpressionField;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

final class DocumentSessionManager extends SessionManager
{
	/** Reserved CONTEXT key carrying the vo-specific runtime metadata. */
	public const CONTEXT_VO_KEY = 'vo';

	/** Named application lock prefix serialising the CONTEXT read-modify-write (M1). */
	private const CONTEXT_LOCK_PREFIX = 'disk_vo_session_ctx_';

	/** Seconds to wait for the per-session CONTEXT lock. */
	private const CONTEXT_LOCK_TIMEOUT = 5;
	private const SESSION_LOOKUP_BATCH_SIZE = 16;
	private const EDIT_SESSION_LOCK_PREFIX = 'disk_vo_edit_';

	/**
	 * Sub-key (inside {@see self::CONTEXT_VO_KEY}) carrying the file `GLOBAL_CONTENT_VERSION`
	 * captured when the session was created. {@see DocumentSession::isOutdatedByFileContent()}
	 * reads it (via {@see DocumentSession::getContentVersionSnapshot()}) to rotate the docKey
	 * of a stale VIEW session by monotonic content version instead of a second-granular
	 * timestamp. Written only here, so non-vibeoffice sessions keep the legacy timestamp check.
	 */
	public const CONTEXT_VO_CONTENT_VERSION_KEY = 'contentVersion';

	/** Fresh original content version recorded after a successful live EDIT platform open. */
	public const CONTEXT_VO_OPENED_CONTENT_VERSION_KEY = 'openedContentVersion';

	/** Latest saved-version ID captured at binding, used only as a legacy receipt boundary. */
	public const CONTEXT_VO_SAVED_VERSION_ID_KEY = 'savedVersionId';

	/**
	 * Sub-key (inside {@see self::CONTEXT_VO_KEY}) carrying the editor visual mode
	 * ({@see \Bitrix\Disk\Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_USUAL} /
	 * {@see \Bitrix\Disk\Document\OnlyOffice\Editor\ConfigBuilder::VISUAL_MODE_COMPACT}) requested
	 * when the session was opened. The config channel resolves the session by hash alone (the
	 * editorMode of the load* action never reaches it directly), so it is persisted here and read
	 * back in {@see \Bitrix\Disk\Controller\Vibeoffice::buildOpenBody()} to inject `editor.ui.mode`.
	 * Written only for a compact open (messenger-call point #4); its absence means the full editor.
	 */
	public const CONTEXT_VO_EDITOR_MODE_KEY = 'editorMode';

	/**
	 * Sub-key (inside {@see self::CONTEXT_VO_KEY}) carrying the map openToken => origin|null declared by
	 * that open attempt. A null value is an explicit omission; a missing token is a legacy attempt.
	 */
	public const CONTEXT_VO_CLIENT_ORIGINS_KEY = 'clientOrigins';

	/** Sub-key carrying the map openToken => {@see OpenAttemptState} of attempts reserved with a state. */
	public const CONTEXT_VO_OPEN_ATTEMPTS_KEY = 'openAttempts';

	/** Sub-key carrying the token of the latest attempt reserved with a state. */
	public const CONTEXT_VO_LAST_OPEN_TOKEN_KEY = 'lastOpenToken';

	/**
	 * Sub-key carrying the map participant => token of the latest attempt of that participant. Visitors of
	 * one public link share the local session, yet each of them opens with an identity of its own.
	 */
	public const CONTEXT_VO_PARTICIPANT_OPEN_TOKENS_KEY = 'participantOpenTokens';

	/**
	 * Sub-key carrying the registry ID of the first attempt reserved with a state: a pending row below it
	 * without a state is a legacy attempt, one above it was given up by the bound of the attempt states.
	 */
	public const CONTEXT_VO_OPEN_ATTEMPT_FLOOR_KEY = 'openAttemptFloor';

	/** Durable marker for an abandoned v1 session whose drain save has not been resolved yet. */
	public const CONTEXT_VO_ABANDONED_SAVE_PENDING_KEY = 'abandonedSavePending';

	protected DocumentService|null $service = DocumentService::Vibeoffice;
	private ?EditSessionAdmission $editSessionAdmission = null;
	private DocumentStateRepository $stateRepository;
	private ?string $preparedExternalHash = null;
	private ?string $restrictionOutcome = null;
	private array $ownedRows = [];
	private array $selectionErrors = [];
	private bool $sessionCreated = false;
	private ?ShortLinkOpening $shortLinkOpening = null;
	private ?string $shortLinkAllowedMode = null;
	private ?UnifiedLinkAccessService $legacyUnifiedLinkAccessService = null;
	private ?string $requiredOwnEditAuthorization = null;

	public function __construct(
		?EditSessionAdmission $editSessionAdmission = null,
		?DocumentStateRepository $stateRepository = null,
	)
	{
		parent::__construct();

		$this->editSessionAdmission = $editSessionAdmission;
		$this->stateRepository = $stateRepository ?? new DocumentStateRepository();
	}

	public function setShortLinkOpening(?ShortLinkOpening $opening, ?string $allowedMode = null): self
	{
		$this->shortLinkOpening = $opening;
		$this->shortLinkAllowedMode = $allowedMode;

		return $this;
	}

	public function getShortLinkOpening(): ?ShortLinkOpening
	{
		return $this->shortLinkOpening;
	}

	/** The generic unified entry supplies its native checker, never a permission snapshot. */
	public function setLegacyUnifiedLinkAccessService(?UnifiedLinkAccessService $service): self
	{
		$this->legacyUnifiedLinkAccessService = $service;

		return $this;
	}

	public function setRequiredOwnEditAuthorization(?string $requiredAuthorization): self
	{
		$this->requiredOwnEditAuthorization = $requiredAuthorization;

		return $this;
	}

	/**
	 * Restores the source channel and authorization constraints from a previously admitted session
	 * when reopening or restoring an edit session. Returns false when the previous session's
	 * short-link source is no longer resolvable and must not degrade into another channel.
	 */
	public function configureFromPreviousSession(
		DocumentSession $previousSession,
		UnifiedLinkAccessService $unifiedLinkAccessService,
	): bool
	{
		$binding = SessionRegistry::findMatchingBinding($previousSession);
		if ($binding === null)
		{
			$objectId = (int)$previousSession->getObjectId();
			$state = $this->stateRepository->getByKey(HostDocumentKey::resolve($previousSession));
			if ($objectId <= 0
				|| ($state !== null && SharedSessionScope::version($state) !== 0)
				|| $this->stateRepository->hasSharedEditMarker($objectId)
				|| SessionRegistry::hasSharedBindingRecord($previousSession))
			{
				return false;
			}
			if ($this->file?->supportsUnifiedLink())
			{
				$this->setLegacyUnifiedLinkAccessService($unifiedLinkAccessService);
			}

			return true;
		}

		$sourceType = $binding['ACCESS_SOURCE_TYPE'] ?? null;
		$access = SharedSessionScope::access($binding);
		$confirmations = is_array($access['context']['confirmationFingerprints'] ?? null)
			? $access['context']['confirmationFingerprints']
			: [];

		if ($sourceType === 'unified')
		{
			$linkId = (int)($binding['ACCESS_SOURCE_ID'] ?? 0);
			$link = $linkId > 0 ? \Bitrix\Disk\ExternalLink::loadById($linkId) : null;
			$opening = $link ? ShortLinkOpening::resolve((string)$link->getShortCode()) : null;
			if ($opening === null || (int)$opening->getExternalLink()->getId() !== $linkId)
			{
				return false;
			}
			$this->setShortLinkOpening($opening, 'edit');
		}

		$requiredAuthorization = SessionRegistry::requiredOwnEditAuthorization($previousSession);
		$this->setRequiredOwnEditAuthorization($requiredAuthorization);
		$useUnifiedLink = match (true)
		{
			SharedEditingAccess::allowsUnifiedLinkConfirmation($sourceType)
				=> $requiredAuthorization === 'internal-unified',
			$sourceType === 'external' => array_key_exists('classicLink', $confirmations),
			default => false,
		};
		if ($useUnifiedLink)
		{
			$this->setLegacyUnifiedLinkAccessService($unifiedLinkAccessService);
		}

		return true;
	}

	public function requiresSharedAdmission(): bool
	{
		return $this->service === DocumentService::Vibeoffice && $this->isLiveEditCreation();
	}

	public function verifySharedEditAccess(): Result
	{
		$this->refreshLiveFile();
		if (!$this->requiresSharedAdmission() || $this->sessionContext === null)
		{
			return (new Result())->addError(new Error('Invalid editing admission.', 'vibeoffice_access_denied'));
		}
		if ($this->shortLinkOpening !== null)
		{
			$this->sessionContext = new DocumentSessionContext(
				$this->sessionContext->getObjectId(),
				$this->sessionContext->getAttachedObjectId(),
				(int)$this->shortLinkOpening->getExternalLink()->getId(),
			);
		}

		return (new SharedEditingAccess())->verify(
			$this->sessionContext,
			$this->shortLinkOpening,
			$this->shortLinkAllowedMode,
			$this->legacyUnifiedLinkAccessService,
			$this->requiredOwnEditAuthorization,
		);
	}

	/** The caller must enter before taking the legacy session lock. */
	public function admitSharedEdit(OpeningBudget $budget, ?string $pullRetryMark = null): Result
	{
		$verified = $this->verifySharedEditAccess();
		if (!$verified->isSuccess())
		{
			return $verified;
		}
		$checker = new SharedEditingAccess();
		$access = $verified->getData();
		$retry = $pullRetryMark === null ? null : (new PullRetryMark())->restoreAdmission(
			$pullRetryMark, $this->sessionContext->getObjectId(), (int)CurrentUser::get()->getId(),
		);
		if ($retry !== null)
		{
			if ($retry['expired'])
			{
				return (new Result())->addError(new Error('Automatic editing retry expired.', PullRetryMark::ERROR_EXPIRED));
			}

			return $budget->remainingMs() > 0
				? $this->resumeSharedEdit($retry['id'], $access, $retry['retiringOriginal'] ?? false)
				: (new Result())->addError(new Error(
					'Shared editing admission must be retried.', SessionRegistry::ERROR_CODE_BUSY,
				));
		}

		return $this->stateRepository->admitSharedEdit(
			$this->buildAdmissionFields(), $access,
			static fn(File $file): Result => $checker->revalidate($file, $access), $budget,
		);
	}

	private function resumeSharedEdit(int $admissionId, array $access, bool $retiringOriginal): Result
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$session = DocumentSession::loadById($admissionId);
			$binding = $session === null ? null : SessionRegistry::findMatchingBinding($session);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		$storedAccess = $binding === null ? null : SharedSessionScope::access($binding);
		if ($storedAccess === null || $storedAccess['actorUserId'] !== $access['actorUserId']
			|| $storedAccess['contextHash'] !== $access['contextHash'])
		{
			return (new Result())->addError(new Error('The editing source is unavailable.', 'vibeoffice_access_denied'));
		}
		$checked = (new SessionRegistry($this->stateRepository))->validateSharedConfig($binding['OPEN_TOKEN'], $retiringOriginal);
		if (!$checked->isSuccess())
		{
			return $checked;
		}

		return $checked->setData([
			'session' => $session,
			'openToken' => $binding['OPEN_TOKEN'],
			'resumed' => true,
		]);
	}

	public function prepareExternalHash(): string
	{
		$externalHash = DocumentSessionTable::generateDocumentKey();
		$this->preparedExternalHash = $externalHash;
		$this->setExternalHash($externalHash);

		return $externalHash;
	}

	/** Internal selection receipt; ownership belongs only to a successfully created VIEW. */
	public function findOrCreateSessionWithOwnership(bool $exactUser = false): Result
	{
		$session = $this->selectSession($exactUser, matchViewContext: false);
		$result = (new Result())->setData([
			'session' => $session,
			'selection' => $session === null ? 'none' : ($this->sessionCreated ? 'new' : 'reused'),
			'ownedRows' => $session === null ? [] : $this->ownedRows,
		]);
		if ($session === null)
		{
			$result->addErrors($this->selectionErrors);
		}

		return $result;
	}

	/** Snapshot shared by ownership receipts and the exact source EDIT of a refused attempt. */
	public static function snapshotSession(DocumentSession $session): array
	{
		return [
			'sessionId' => (int)$session->getId(),
			'externalHash' => $session->getExternalHash(),
			'hostDocKey' => HostDocumentKey::resolve($session),
			'objectId' => (int)$session->getObjectId(),
			'versionId' => $session->getVersionId(),
			'attachedObjectId' => $session->getContext()?->getAttachedObjectId(),
			'userId' => $session->getUserId(),
			'externalLinkId' => $session->getExternalLinkId(),
			'type' => $session->getType(),
			'service' => $session->getService()?->value,
		];
	}

	public function findOrCreateSession($exactUser = false, ?int $viewEditorMode = null): ?DocumentSession
	{
		return $this->selectSession($exactUser, $viewEditorMode);
	}

	public function persistInitialEditorMode(DocumentSession $session, int $mode): void
	{
		if ($this->sessionCreated && $mode === ConfigBuilder::VISUAL_MODE_COMPACT)
		{
			// Reusing a wrapper must preserve the input of its first OPEN.
			$this->persistSessionMetadata($session, [self::CONTEXT_VO_EDITOR_MODE_KEY => $mode]);
		}
	}

	private function selectSession(
		bool $exactUser,
		?int $viewEditorMode = null,
		bool $matchViewContext = true,
	): ?DocumentSession
	{
		$this->ownedRows = [];
		$this->sessionCreated = false;
		$this->selectionErrors = [];
		$this->refreshLiveFile();
		$this->restrictionOutcome = null;

		if ($this->sessionType !== DocumentSession::TYPE_EDIT)
		{
			return $this->findOrCreatePinnedSession($exactUser, $viewEditorMode, $matchViewContext);
		}

		$requestedSessionType = $this->sessionType;
		$reservationKey = $this->prepareExternalHash();
		$ticket = $this->getEditSessionAdmission()->admit(
			$this->getAdmissionObjectId(),
			$this->userId,
			$reservationKey,
		);
		if (!$ticket->isAllowed())
		{
			$this->restrictionOutcome = $ticket->getOutcome();
			$this->sessionType = DocumentSession::TYPE_VIEW;
		}

		try
		{
			return $this->findOrCreatePinnedSession($exactUser, $viewEditorMode, $matchViewContext);
		}
		finally
		{
			$this->sessionType = $requestedSessionType;
		}
	}

	private function findOrCreatePinnedSession(
		bool $exactUser,
		?int $viewEditorMode,
		bool $matchViewContext,
	): ?DocumentSession
	{
		$file = $this->file ?: $this->attachedObject?->getFile();
		$matchEditContext = $this->getEffectiveSessionType() === DocumentSession::TYPE_EDIT
			&& $this->sessionContext !== null;
		if ($matchEditContext)
		{
			$session = $this->findOwnSessionInContext(
				$this->buildFilter(),
				fn(DocumentSession $session): bool => $this->isInRequestedContext($session)
					&& (!$file || $this->stateRepository->isCurrentGeneration($session, $file)),
			) ?? $this->findSession($exactUser);
		}
		elseif ($matchViewContext && $this->getEffectiveSessionType() === DocumentSession::TYPE_VIEW)
		{
			$session = $this->findViewSessionInContext($exactUser, $viewEditorMode);
		}
		else
		{
			$session = $this->findSession($exactUser);
		}

		if (!$session)
		{
			return $this->addSession();
		}

		if ($file && !$this->stateRepository->isCurrentGeneration($session, $file))
		{
			return $this->addSession();
		}

		$registry = new SessionRegistry($this->stateRepository);
		if ($registry->canContinueAddressedOpen($session))
		{
			if (
				!$session->belongsToUser($this->getUserId())
				|| $registry->isAddressedOpenOutsideReplayWindow($session)
			)
			{
				return $this->addSession();
			}
		}

		if ($session->isNonActive())
		{
			return $this->createPinnedSession(
				fn() => $this->createOwnSession($session, false),
				errorSource: $session,
			);
		}

		if (!$session->belongsToUser($this->getUserId()))
		{
			return $this->createPinnedSession(
				fn() => $this->createOwnSession($session, true),
				$session,
			);
		}

		if ($matchEditContext && !$this->isInRequestedContext($session))
		{
			return $this->forkEditSessionIntoRequestedContext($session);
		}

		return $session;
	}

	private function forkEditSessionIntoRequestedContext(DocumentSession $session): ?DocumentSession
	{
		$fork = $this->createPinnedSession(
			fn() => $session->forkForUser($this->getUserId(), $this->sessionContext),
			$session,
		);
		// The platform grant belongs to the user and the document and is shared with the fork: it is not revoked.
		if ($fork && $this->hasLostEditRights($session))
		{
			$session->delete();
		}

		return $fork;
	}

	private function hasLostEditRights(DocumentSession $session): bool
	{
		$file = $session->getFile();
		$securityContext = $file?->getStorage()?->getSecurityContext($session->getUserId());
		if (!$file instanceof File || $securityContext === null)
		{
			return false;
		}

		try
		{
			if ($session->canEdit($securityContext))
			{
				return false;
			}
			$attachedObject = $session->getContext()?->getAttachedObject();
		}
		catch (\Bitrix\Main\ArgumentException|\TypeError)
		{
			return false;
		}

		if ($file->supportsUnifiedLink())
		{
			$unifiedLinkAccessLevel = ServiceLocator::getInstance()
				->get(UnifiedLinkAccessService::class)
				->check($file, $attachedObject, $session->getUserId())
			;
			if ($unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Edit->value)
			{
				return false;
			}
		}

		return true;
	}

	private function findOwnSessionInContext(array $filter, callable $isInContext): ?DocumentSession
	{
		do
		{
			$sessions = DocumentSession::getModelList([
				'filter' => $filter,
				'order' => ['ID' => 'DESC'],
				'limit' => self::SESSION_LOOKUP_BATCH_SIZE,
			]);
			foreach ($sessions as $session)
			{
				if ($isInContext($session))
				{
					return $session;
				}
				$filter['<ID'] = $session->getId();
			}
		}
		while (count($sessions) === self::SESSION_LOOKUP_BATCH_SIZE);

		return null;
	}

	private function findViewSessionInContext(bool $exactUser, ?int $editorMode): ?DocumentSession
	{
		$filter = $this->buildFilter();
		$session = $this->findOwnSessionInContext(
			$filter,
			fn(DocumentSession $session): bool => $this->isCompatibleViewSession($session, $editorMode),
		);
		if ($session)
		{
			return $session;
		}

		if ($exactUser)
		{
			return null;
		}

		// A session owned by another user is forked with the requested context.
		unset($filter['USER_ID'], $filter['<ID']);
		$filter['!=USER_ID'] = $this->getUserId();
		$sessions = DocumentSession::getModelList([
			'filter' => $filter,
			'order' => ['ID' => 'DESC'],
			'limit' => 1,
		]);

		return $sessions[0] ?? null;
	}

	private function isCompatibleViewSession(DocumentSession $session, ?int $editorMode): bool
	{
		return $this->isInRequestedContext($session)
			&& ($editorMode === null || $editorMode === (
				self::extractVoMetadata($session)[self::CONTEXT_VO_EDITOR_MODE_KEY] ?? ConfigBuilder::VISUAL_MODE_USUAL
			));
	}

	private function isInRequestedContext(DocumentSession $session): bool
	{
		$requestedContext = $this->sessionContext;
		try
		{
			$context = $session->getContext();
		}
		catch (\Bitrix\Main\ArgumentException|\TypeError)
		{
			return false;
		}

		return $requestedContext !== null && $context !== null
			&& $requestedContext->getObjectId() === $context->getObjectId()
			&& $requestedContext->getAttachedObjectId() === $context->getAttachedObjectId()
			&& $requestedContext->getExternalLinkId() === $context->getExternalLinkId();
	}

	private function createPinnedSession(
		callable $factory,
		?DocumentSession $source = null,
		?DocumentSession $errorSource = null,
	): ?DocumentSession
	{
		$errorSource ??= $source;
		$previousErrors = $this->getErrors();
		$previousSourceErrors = $errorSource?->getErrors() ?? [];
		$result = $this->stateRepository->createSession($factory, $source, $this->getCreationScope($errorSource));
		if (!$result->isSuccess())
		{
			$this->errorCollection->add(array_filter(
				$errorSource?->getErrors() ?? [],
				static fn(Error $error): bool => !in_array($error, $previousSourceErrors, true),
			));
			$this->selectionErrors = $result->getErrors();
			foreach ($this->getErrors() as $error)
			{
				if (!in_array($error, $previousErrors, true))
				{
					$this->selectionErrors[] = $error;
				}
			}
			$this->errorCollection->add($result->getErrors());

			return null;
		}

		$session = $result->getData()['session'];
		$this->sessionCreated = true;
		if ($session->isView())
		{
			$this->ownedRows[] = self::snapshotSession($session);
		}

		return $session;
	}

	public function forkExpiredOpenSession(DocumentSession $blocked): ?DocumentSession
	{
		return $this->createPinnedSession(function () use ($blocked): ?DocumentSession {
			$fork = $blocked->forkForUser((int)$blocked->getUserId(), $blocked->getContext());

			return $fork && $this->carryEditorMode($blocked, $fork) ? $fork : null;
		}, $blocked);
	}

	private function carryEditorMode(DocumentSession $source, DocumentSession $fork): bool
	{
		$mode = self::extractVoMetadata($source)[self::CONTEXT_VO_EDITOR_MODE_KEY] ?? null;
		if ($mode === null)
		{
			return true;
		}
		$metadata = [self::CONTEXT_VO_EDITOR_MODE_KEY => $mode];

		return $this->isLiveEditCreation($source)
			? $this->mergeVoMetadataLocked($fork, static fn(array $vo): array => array_merge($vo, $metadata))
			: $this->persistSessionMetadata($fork, $metadata);
	}

	public function getRestrictionOutcome(): ?string
	{
		return $this->restrictionOutcome;
	}

	protected function getLockKey(): string
	{
		if ($this->sessionType !== DocumentSession::TYPE_EDIT)
		{
			return parent::getLockKey();
		}

		return self::EDIT_SESSION_LOCK_PREFIX . $this->getAdmissionObjectId() . '_' . (int)$this->userId;
	}

	private function getEditSessionAdmission(): EditSessionAdmission
	{
		return $this->editSessionAdmission ??= new EditSessionAdmission();
	}

	private function getAdmissionObjectId(): int
	{
		if ($this->version)
		{
			return (int)$this->version->getObjectId();
		}

		if ($this->file)
		{
			return (int)$this->file->getRealObjectId();
		}

		if ($this->attachedObject)
		{
			return (int)$this->attachedObject->getObjectId();
		}

		return (int)$this->sessionContext->getObjectId();
	}

	protected function buildFields(): array
	{
		$fields = parent::buildFields();
		$fields['TYPE'] = $this->getEffectiveSessionType();
		if ($this->preparedExternalHash !== null)
		{
			$fields['EXTERNAL_HASH'] = $this->preparedExternalHash;
		}

		return $fields;
	}

	/**
	 * Keeps the two opening channels apart: an internal opening (no `externalLinkId` in the session
	 * context) must not pick up a session created behind a public link, because the internal config
	 * channel refuses a session carrying an `ExternalLink`
	 * ({@see \Bitrix\Disk\Controller\Vibeoffice::getEditorConfigForUnifiedLinkAction()}) and the editor
	 * would only render the generic error state. An external opening keeps the same condition the base
	 * {@see SessionManager::findSession()} already applies for its own link.
	 */
	protected function buildFilter(): array
	{
		$filter = parent::buildFilter();
		unset($filter['=EXTERNAL_HASH']);
		$filter['=EXTERNAL_LINK_ID'] = $this->sessionContext?->getExternalLinkId();

		return $filter;
	}

	/** The legacy factory must not insert a local row before waiting for the real file. */
	private function getCreationScope(?DocumentSession $source): ?array
	{
		$type = $this->getEffectiveSessionType() ?? $source?->getType();
		$versionId = $this->version?->getId() ?? $source?->getVersionId();
		if ($type !== DocumentSession::TYPE_EDIT || (int)$versionId !== 0
			|| ($this->attachedObject && $this->attachedObject->isSpecificVersion()))
		{
			return null;
		}
		$file = $this->file ?: $this->attachedObject?->getFile();
		$objectId = (int)($file?->getRealObjectId() ?? $source?->getObjectId());
		if ($objectId <= 0)
		{
			return null;
		}
		$context = $this->sessionContext ?? $source?->getContext();

		return [
			'OBJECT_ID' => $objectId,
			'VERSION_ID' => 0,
			'SESSION_TYPE' => DocumentSession::TYPE_EDIT,
			'EXTERNAL_LINK_ID' => (int)$context?->getExternalLinkId(),
		];
	}

	/** @return array{fields: array, hasUploadCleanupMarker: ?bool} */
	public function buildAdmissionFields(): array
	{
		$fields = $this->buildFields();
		$fields['CONTEXT'] = $this->sessionContext->toJson();
		$fields['EXTERNAL_LINK_ID'] = $this->sessionContext->getExternalLinkId();
		$fields['SERVICE'] = $this->service->value;
		$file = $this->file ?: $this->attachedObject?->getFile();
		$fields['OWNER_ID'] = $this->resolveCreationOwner($file, null);

		return [
			'fields' => $fields,
			'hasUploadCleanupMarker' => $file?->getRealObject()->getUploadCleanupMarkerPresenceHint(),
		];
	}

	private function resolveCreationOwner(?File $file, ?int $inheritedOwnerId): ?int
	{
		if ($file === null || $this->sessionContext === null)
		{
			return null;
		}
		$checker = new SharedEditingAccess();
		$verified = $checker->verify(
			$this->sessionContext, $this->shortLinkOpening, $this->shortLinkAllowedMode,
			$this->legacyUnifiedLinkAccessService,
		);
		if (!$verified->isSuccess())
		{
			return null;
		}

		return $checker->resolveOwner($file, $verified->getData(), $inheritedOwnerId);
	}

	private function isLiveEditCreation(?DocumentSession $source = null): bool
	{
		return ($this->getEffectiveSessionType() ?? $source?->getType()) === DocumentSession::TYPE_EDIT
			&& (int)($this->version?->getId() ?? $source?->getVersionId()) === 0
			&& !$this->attachedObject?->isSpecificVersion();
	}

	public function addSession(): ?DocumentSession
	{
		return $this->createPinnedSession(function (): ?DocumentSession {
			if (!$this->isLiveEditCreation())
			{
				return parent::addSession();
			}
			$payload = $this->buildAdmissionFields();

			return $this->addOwnedSession($payload);
		});
	}

	private function addOwnedSession(array $payload): ?DocumentSession
	{
		if ((int)($payload['fields']['OWNER_ID'] ?? 0) <= 0)
		{
			$this->errorCollection->addOne(new \Bitrix\Disk\Internals\Error\Error(
				'The editing owner is unavailable.', 'vibeoffice_owner_unavailable',
			));

			return null;
		}

		return DocumentSession::add($payload['fields'], $this->errorCollection, $payload['hasUploadCleanupMarker']);
	}

	private function createOwnSession(DocumentSession $source, bool $keepHash): ?DocumentSession
	{
		if (!$this->isLiveEditCreation($source))
		{
			return $keepHash
				? $source->forkForUser($this->getUserId(), $this->sessionContext)
				: $source->cloneWithNewHash($this->getUserId(), $this->sessionContext);
		}
		$payload = $this->buildAdmissionFields();
		$payload['fields']['TYPE'] ??= $source->getType();
		if ($payload['fields']['OWNER_ID'] === null)
		{
			$payload['fields']['OWNER_ID'] = $this->resolveCreationOwner(
				$this->file ?: $this->attachedObject?->getFile(), $source->getOwnerId(),
			);
		}
		$payload['fields']['IS_EXCLUSIVE'] = $source->isExclusive();
		if ($keepHash)
		{
			$payload['fields']['EXTERNAL_HASH'] = $source->getExternalHash();
		}
		else
		{
			unset($payload['fields']['EXTERNAL_HASH']);
		}

		return $this->addOwnedSession($payload);
	}

	/**
	 * Pins the content counter and latest saved-version ID as receipt boundaries at opening.
	 */
	public function persistContentVersionSnapshot(DocumentSession $documentSession, ?File $file = null): bool
	{
		$objectId = $file ? (int)$file->getRealObjectId() : (int)$documentSession->getObjectId();
		if ($objectId !== (int)$documentSession->getObjectId())
		{
			return false;
		}
		$snapshot = FileTable::query()
			->setSelect(['GLOBAL_CONTENT_VERSION', 'SAVED_VERSION_ID'])
			->registerRuntimeField(new Reference(
				'SAVED_VERSION',
				VersionTable::class,
				['=this.ID' => 'ref.OBJECT_ID'],
				['join_type' => 'LEFT'],
			))
			->registerRuntimeField(new ExpressionField('SAVED_VERSION_ID', 'MAX(%s)', ['SAVED_VERSION.ID']))
			->where('ID', $objectId)
			->setGroup(['ID', 'GLOBAL_CONTENT_VERSION'])
			->fetch()
		;
		if (!$snapshot || $snapshot['GLOBAL_CONTENT_VERSION'] === null)
		{
			return false;
		}

		return $this->persistSessionMetadata($documentSession, [
			self::CONTEXT_VO_CONTENT_VERSION_KEY => (int)$snapshot['GLOBAL_CONTENT_VERSION'],
			self::CONTEXT_VO_SAVED_VERSION_ID_KEY => (int)$snapshot['SAVED_VERSION_ID'],
		]);
	}

	/** Returns the latest saved-version ID of a real file, or zero before its first version. */
	public static function getLatestSavedVersionId(int $objectId): int
	{
		$row = VersionTable::query()
			->setSelect(['ID'])
			->where('OBJECT_ID', $objectId)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
			->fetch()
		;

		return $row ? (int)$row['ID'] : 0;
	}

	public function cloneSessionWithCurrentContentVersion(
		DocumentSession $documentSession,
		int $userId,
	): ?DocumentSession
	{
		$file = File::loadById($documentSession->getObjectId()) ?: $documentSession->getFile();
		$this
			->setFile($file)
			->setVersion($documentSession->getVersion())
		;

		return $this->createPinnedSession(function () use ($documentSession, $userId): ?DocumentSession {
			if ($this->isLiveEditCreation($documentSession))
			{
				$this->setUserId($userId)->setSessionContext(
					$documentSession->getContext() ?? DocumentSessionContext::buildByFile($this->file),
				);
				$this->setAttachedObject($this->sessionContext->getAttachedObject());
				$fork = $this->createOwnSession($documentSession, false);
			}
			else
			{
				$fork = $documentSession->cloneWithNewHash($userId, $documentSession->getContext());
			}

			return $fork && $this->carryEditorMode($documentSession, $fork) ? $fork : null;
		}, errorSource: $documentSession);
	}

	/**
	 * Current monotonic content version of the live file the session points at.
	 *
	 * Deliberately NOT set for a version-pinned session ({@see DocumentSession::isVersion()}):
	 * such a view streams a fixed historical version, while
	 * {@see DocumentSession::isOutdatedByFileContent()} compares against the live file's
	 * version — stamping it would rotate the docKey on every open as soon as the live file
	 * moves ahead. Version-pinned sessions therefore keep the legacy timestamp check
	 * (which never rotates them either).
	 *
	 * The live file is resolved from {@see SessionManager::$file} when an explicit file was
	 * set, but the typical Disk path (CRM/comments/activity stream) opens a document through
	 * an {@see \Bitrix\Disk\AttachedObject} and leaves `$this->file` null (the controller
	 * calls `setFile($object)` with a null `$object`, resolving the real file as
	 * `$attachedObject->getFile()`). In that case we fall back to the attached object's live
	 * file ({@see \Bitrix\Disk\AttachedObject::getFile()} returns the underlying
	 * {@see \Bitrix\Disk\File} or null), so attachedObject-opened VIEW sessions also get the
	 * content-version snapshot. Returns null when no live file is available (best-effort).
	 */
	private function resolveContentVersion(): ?int
	{
		if ($this->version)
		{
			return null;
		}

		$file = $this->file ?: $this->attachedObject?->getFile();
		if ($file)
		{
			return (int)$file->getGlobalContentVersion();
		}

		return null;
	}

	private function refreshLiveFile(): void
	{
		if ($this->version || $this->attachedObject?->isSpecificVersion())
		{
			return;
		}

		$file = $this->file ?: $this->attachedObject?->getFile();
		if (!$file)
		{
			return;
		}

		$freshFile = File::loadById($file->getId());
		if ($freshFile)
		{
			$this->file = $freshFile;
		}
	}

	/**
	 * Persists the minimal vo-metadata subset host needs to re-issue the config and to
	 * drain (Q-3): the platform `session_id`, the last `editor_key`, `rev`. Stored under
	 * the reserved {@see self::CONTEXT_VO_KEY} sub-key of the session CONTEXT JSON, merged
	 * over any previously stored vo-metadata, alongside (never overwriting) the base
	 * DocumentSessionContext keys.
	 *
	 * Failover/refresh itself is driven by the frontend helper over SSE; the host only
	 * keeps what it needs to resolve `refresh_url`/re-open and for drain.
	 *
	 * @param array<string, mixed> $metadata e.g. ['session_id' => …, 'editor_key' => …, 'rev' => …]
	 */
	public function persistSessionMetadata(DocumentSession $documentSession, array $metadata): bool
	{
		$metadata = array_filter($metadata, static fn($value) => $value !== null);
		if (empty($metadata))
		{
			return false;
		}

		return $this->mergeVoMetadata($documentSession, static function (array $existingVo) use ($metadata): ?array {
			if (
				isset($existingVo[HostDocumentKey::CONTEXT_KEY], $metadata[HostDocumentKey::CONTEXT_KEY])
				&& $existingVo[HostDocumentKey::CONTEXT_KEY] !== $metadata[HostDocumentKey::CONTEXT_KEY]
			)
			{
				return null;
			}

			return array_merge($existingVo, $metadata);
		});
	}

	/**
	 * Records the origin (or its omission) an open attempt declares. The snapshot of a token is
	 * immutable: a repeated call for a known token keeps the stored value.
	 */
	public function persistClientOriginSnapshot(
		DocumentSession $session,
		string $openToken,
		?string $origin,
		bool $sessionRowLocked = false,
	): bool
	{
		if ($openToken === '')
		{
			return false;
		}

		return $this->mergeVoMetadata($session, static function (array $existingVo) use ($openToken, $origin): ?array {
			$origins = $existingVo[self::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? [];
			if (!is_array($origins))
			{
				return null;
			}
			if (array_key_exists($openToken, $origins))
			{
				return $existingVo;
			}
			$origins[$openToken] = $origin;
			$existingVo[self::CONTEXT_VO_CLIENT_ORIGINS_KEY] = $origins;

			return $existingVo;
		}, sessionRowLocked: $sessionRowLocked);
	}

	/**
	 * Applies a transition of the open attempt states on the freshest vo metadata. The transition gets the
	 * whole fresh vo array and returns it changed, or null to refuse the write.
	 *
	 * @param callable(array): ?array $transition
	 */
	public function persistOpenAttemptTransition(
		DocumentSession $session,
		callable $transition,
		?string &$failureReason = null,
		bool $sessionRowLocked = false,
	): bool
	{
		return $this->mergeVoMetadata($session, $transition, $failureReason, $sessionRowLocked);
	}

	/** The caller has already locked the local row after its real file. No transaction or mutex is added. */
	public function mergeVoMetadataLocked(DocumentSession $session, callable $merge): bool
	{
		if (!DocumentStateRepository::hasOpenTransaction() || !DocumentStateRepository::holdsAnyLock()
			|| !$session->getId() || $session->getService() !== DocumentService::Vibeoffice)
		{
			return false;
		}
		$raw = $this->readFreshContextRaw((int)$session->getId());
		if ($raw === null)
		{
			return false;
		}
		return $this->writeVoMetadata((int)$session->getId(), $raw, $merge);
	}

	private function writeVoMetadata(int $sessionId, string $raw, callable $merge, ?string &$failureReason = null): bool
	{
		$context = $this->decodeContext($raw);
		$existing = is_array($context[self::CONTEXT_VO_KEY] ?? null) ? $context[self::CONTEXT_VO_KEY] : [];
		$vo = $merge($existing);
		if (!is_array($vo) || (isset($existing[HostDocumentKey::CONTEXT_KEY])
			&& ($vo[HostDocumentKey::CONTEXT_KEY] ?? null) !== $existing[HostDocumentKey::CONTEXT_KEY]))
		{
			return false;
		}
		$context[self::CONTEXT_VO_KEY] = $vo;

		if (isset($vo[SharedOpenRequest::CONTEXT_KEY]))
		{
			if (!is_array($vo[SharedOpenRequest::CONTEXT_KEY]))
			{
				return false;
			}
			$context[self::CONTEXT_VO_KEY][SharedOpenRequest::CONTEXT_KEY] = array_intersect_key(
				$vo[SharedOpenRequest::CONTEXT_KEY], $vo[self::CONTEXT_VO_OPEN_ATTEMPTS_KEY] ?? [],
			);
		}
		$encoded = Json::encode($context);
		if (isset($vo[SharedOpenRequest::CONTEXT_KEY]) && strlen($encoded) > SharedOpenRequest::MAX_CONTEXT_BYTES)
		{
			return false;
		}
		$result = DocumentSessionTable::update($sessionId, ['CONTEXT' => $encoded]);
		if (!$result->isSuccess())
		{
			$failureReason = 'registry_write_failed';
		}
		return $result->isSuccess();
	}

	/**
	 * Read-modify-write of the vo sub-key on the freshest CONTEXT. A caller that already holds the row
	 * must skip the named lock, since a different connection can hold it while waiting for the row.
	 * The merge returns null to refuse the write.
	 *
	 * @param callable(array): ?array $merge
	 */
	private function mergeVoMetadata(
		DocumentSession $documentSession,
		callable $merge,
		?string &$failureReason = null,
		bool $sessionRowLocked = false,
	): bool
	{
		$failureReason = null;
		$sessionId = (int)$documentSession->getId();
		if (!$sessionId)
		{
			$failureReason = 'context_unavailable';

			return false;
		}

		$connection = Application::getConnection();
		$key = HostDocumentKey::resolve($documentSession);
		$underDocument = DocumentStateRepository::isDocumentLocked($key)
			&& DocumentStateRepository::hasOpenTransaction();
		if ($underDocument)
		{
			$row = DocumentStateRepository::fetchForUpdate(
				DocumentSessionTable::query()->setSelect(['*'])->where('ID', $sessionId),
			);
			$fresh = $row ? DocumentSession::buildFromArray($row) : null;
			$state = (new DocumentStateRepository())->getByKey($key);
			if (!$fresh || !$state || HostDocumentKey::resolve($fresh) !== $key
				|| (int)$fresh->getObjectId() !== (int)$state['OBJECT_ID']
				|| $fresh->getService() !== DocumentService::Vibeoffice)
			{
				$failureReason = 'context_unavailable';

				return false;
			}
			return $this->writeVoMetadata($sessionId, (string)$row['CONTEXT'], $merge, $failureReason);
		}
		$inTransaction = $this->hasTransaction();
		if ($sessionRowLocked && !$inTransaction)
		{
			$failureReason = 'context_unavailable';

			return false;
		}
		$lockName = $sessionRowLocked ? null : self::getSessionContextLockName($sessionId);
		if ($lockName !== null && !$connection->lock($lockName, self::CONTEXT_LOCK_TIMEOUT))
		{
			$failureReason = 'context_lock_failed';

			return false;
		}

		$ownsTransaction = false;
		try
		{
			if (!$inTransaction)
			{
				$connection->startTransaction();
				$ownsTransaction = true;
			}
			$rawContext = $this->readFreshContextRaw($sessionId);
			if ($rawContext === null)
			{
				$failureReason = 'context_unavailable';

				return false;
			}
			$written = $this->writeVoMetadata($sessionId, $rawContext, $merge, $failureReason);
			if ($written && $ownsTransaction)
			{
				$connection->commitTransaction();
				$ownsTransaction = false;
			}

			return $written;
		}
		finally
		{
			try
			{
				if ($ownsTransaction)
				{
					$connection->rollbackTransaction();
				}
			}
			finally
			{
				if ($lockName !== null)
				{
					$connection->unlock($lockName);
				}
			}
		}
	}

	/**
	 * Re-reads the freshest CONTEXT JSON straight from the DB (bypassing any model-level cache)
	 * so the merge in {@see self::persistSessionMetadata()} runs on the latest stored value.
	 */
	private function readFreshContextRaw(int $sessionId): ?string
	{
		$query = DocumentSessionTable::query()->setSelect(['CONTEXT'])->where('ID', $sessionId);
		$context = DocumentStateRepository::fetchForUpdate($query)['CONTEXT'] ?? null;

		return is_string($context) ? $context : null;
	}

	public static function getSessionContextLockName(int $sessionId): string
	{
		return self::CONTEXT_LOCK_PREFIX . $sessionId;
	}

	private function hasTransaction(): bool
	{
		return DocumentStateRepository::hasOpenTransaction();
	}

	/**
	 * Reads the vo-metadata subset previously stored by {@see self::persistSessionMetadata()}.
	 *
	 * @return array<string, mixed>
	 */
	public static function extractVoMetadata(DocumentSession $documentSession): array
	{
		$context = self::decodeContext($documentSession->getContextRaw());

		$vo = $context[self::CONTEXT_VO_KEY] ?? null;

		return is_array($vo) ? $vo : [];
	}

	public static function hasAbandonedSavePending(DocumentSession $documentSession): bool
	{
		return (self::extractVoMetadata($documentSession)[self::CONTEXT_VO_ABANDONED_SAVE_PENDING_KEY] ?? false) === true;
	}

	public static function withAbandonedSavePending(?string $raw, bool $pending): ?string
	{
		$context = self::decodeContext($raw);
		$vo = is_array($context[self::CONTEXT_VO_KEY] ?? null) ? $context[self::CONTEXT_VO_KEY] : [];
		if ($pending)
		{
			$vo[self::CONTEXT_VO_ABANDONED_SAVE_PENDING_KEY] = true;
		}
		else
		{
			unset($vo[self::CONTEXT_VO_ABANDONED_SAVE_PENDING_KEY]);
		}
		$context[self::CONTEXT_VO_KEY] = $vo;
		try
		{
			return Json::encode($context);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * Decodes the session CONTEXT JSON into an array. Returns an empty array when the raw
	 * value is null/empty, the JSON is invalid, or it does not decode to an array.
	 *
	 * @return array<string, mixed>
	 */
	private static function decodeContext(?string $raw): array
	{
		if ($raw === null || $raw === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($raw);
		}
		catch (\Throwable)
		{
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}
}
