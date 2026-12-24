<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice;

use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Logging\DatabaseErrorDiagnostic;
use Bitrix\Disk\Document\Vibeoffice\Models\DocumentStateTable;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\DeliveryTable;
use Bitrix\Disk\Document\Vibeoffice\Webhook\WebhookProcessor;
use Bitrix\Disk\File;
use Bitrix\Disk\Internals\FileTable;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UuidGenerator;

class SessionRegistry
{
	use OpenRecoveryRegistry;
	/** A refusal of the registry the open path cannot repeat its way out of. */
	public const ERROR_CODE_FAILED = 'vibeoffice_registry_failed';
	public const ERROR_CODE_READ_TIMEOUT = 'vibeoffice_registry_read_timeout';

	/**
	 * A refusal the document is merely busy with: the metadata of the open could not be written
	 * while a save of the same document held the session context. Before the retry cycle such a
	 * write was best-effort and never failed an open, so it is answered with the screen of the
	 * branch of saving instead of the generic failure.
	 */
	public const ERROR_CODE_BUSY = 'vibeoffice_registry_busy';

	/** The local budget of an unresolved attempt ran out; the attempt is retained, not replaced. */
	public const ERROR_CODE_OPEN_EXPIRED = 'open_operation_expired';

	/**
	 * The latest attempt of the local session is not resolved: a send of it may still reach the platform,
	 * it was stopped, or its reopen belongs to another caller. No new identity and no new send is made.
	 */
	public const ERROR_CODE_OPEN_UNRESOLVED = 'open_operation_unresolved';
	public const ERROR_CODE_OPEN_SEALED = 'open_operation_sealed';
	public const ERROR_CODE_OPEN_ATTEMPT_MISSING = 'open_recovery_attempt_missing';

	public const ERROR_DATA_SESSION_REPLACEABLE = 'sessionReplaceable';

	private const ADDRESSED_CLOSE = 'addressedOpenClosures';
	private const OPEN_REPLAY_BODY = 'openReplayBody';
	private const MAX_EVENT_SESSIONS = 2000;
	/**
	 * The bound of attempt states one local session keeps in its CONTEXT: visitors of a public link share
	 * it, and the column must not outgrow its type (TEXT of MySQL) whatever their number.
	 */
	private const MAX_OPEN_ATTEMPTS = 64;
	/** Leave room for the surrounding context in the portable TEXT column. */
	private const MAX_OPEN_CONTEXT_BYTES = 58_000;
	private const OPEN_TOKEN_MAX_AGE_SECONDS = 7 * 24 * 3600;
	private const UNBOUND_CLOSE_WAIT_SECONDS = 60;
	private const PARTICIPANT_PATTERN = '/^[a-f0-9]{64}$/D';
	private const READ_TIMEOUT_ERROR_CODES = ['57014', '55P03', 1205, 1969, 3024];

	protected array $tokenSessionIds = [];

	private ?ClientOriginProviderInterface $clientOriginProvider;
	/** @var \WeakMap<Result, array>|null */
	private ?\WeakMap $openRefusalDiagnostics = null;

	public function __construct(
		private readonly DocumentStateRepository $stateRepository = new DocumentStateRepository(),
		?ClientOriginProviderInterface $clientOriginProvider = null,
		private readonly ?Open\EntryAdmission $viewEntry = null,
	)
	{
		$this->clientOriginProvider = $clientOriginProvider;
	}

	public function getOpenRowsBySessionIds(array $documentSessionIds): Result
	{
		$ids = [];
		foreach ($documentSessionIds as $id)
		{
			if (is_int($id) && $id > 0)
			{
				$ids[$id] = $id;
			}
		}
		$rowsBySessionId = array_fill_keys($ids, []);
		if (!$ids)
		{
			return (new Result())->setData(['rowsBySessionId' => $rowsBySessionId]);
		}

		try
		{
			if (DocumentStateRepository::hasOpenTransaction())
			{
				return $this->failure('An open transaction prevents a current registry read.');
			}
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$connection = Application::getConnection();
				foreach (array_chunk($ids, 300) as $chunk)
				{
					$query = PlatformSessionTable::query()
						->setSelect(SharedEditingSchema::sessionFields())
						->whereIn('DOCUMENT_SESSION_ID', $chunk)
					;
					$rows = $connection->query($query->getQuery());
					while ($row = $rows->fetch())
					{
						$id = (int)$row['DOCUMENT_SESSION_ID'];
						if (!array_key_exists($id, $rowsBySessionId))
						{
							return $this->failure('Invalid registry session binding.');
						}
						$rowsBySessionId[$id][] = $row;
					}
				}
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
		}
		catch (\Throwable $exception)
		{
			$code = DatabaseErrorDiagnostic::fromException($exception)['db_error_code'] ?? null;
			if (in_array($code, self::READ_TIMEOUT_ERROR_CODES, true))
			{
				return $this->failure('The current registry read timed out.', self::ERROR_CODE_READ_TIMEOUT);
			}

			return $this->failure('The current registry state is unavailable.');
		}

		return (new Result())->setData(['rowsBySessionId' => $rowsBySessionId]);
	}

	public static function findMatchingBinding(DocumentSession $session, ?string $openToken = null): ?array
	{
		if ((int)$session->getId() <= 0 || !SharedEditingSchema::isReady())
		{
			return null;
		}

		$rows = Models\PlatformSessionTable::getList([
			'select' => SharedEditingSchema::sessionFields(),
			'filter' => ['=DOCUMENT_SESSION_ID' => (int)$session->getId()] + ($openToken !== null ? ['=OPEN_TOKEN' => $openToken] : []),
			'order' => ['ID' => 'DESC'],
		])->fetchAll();
		foreach ($rows as $row)
		{
			if (SharedSessionScope::matchesBinding($session, $row))
			{
				return $row;
			}
		}

		return null;
	}

	/** Null leaves a different entry or a carrier without an opening to the component's native access check. */
	public static function canReadUnifiedView(DocumentSession $session, ?\Bitrix\Main\Engine\CurrentUser $user): ?bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$token = OpenAttemptState::readLastToken($vo);
		if (!$session->isView() || !isset($vo['viewKey']) || $session->getExternalLinkId() || !$token)
		{
			return null;
		}
		$row = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())->where('OPEN_TOKEN', $token)->fetch();
		if (!$row || !SharedSessionScope::matchesViewBinding($session, $row))
		{
			return false;
		}
		$context = SharedSessionScope::access($row)['context'];
		if ($context['channel'] !== 'unified')
		{
			return null;
		}
		if (!$user || !$session->belongsToUser((int)$user->getId()) || !$session->isActive()
			|| !in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true)
			|| !Open\EntryAdmission::canRetainView($session, $row))
		{
			return false;
		}
		$file = File::loadById((int)$context['sourceObjectId']);
		$entry = $file ? Open\EntryAdmission::resolve('unified', [
			'uniqueCode' => $file->getUniqueCode(), 'attachedId' => (int)$context['attachedId'],
			'versionId' => (int)$context['versionId'],
		], $user) : null;

		return $entry !== null && $entry->viewFingerprint() === $vo['viewEntry'];
	}

	public static function allowsViewSource(
		DocumentSession $session,
		array $state,
		?int $versionId,
		?string $sourceVersion,
	): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$token = OpenAttemptState::readLastToken($vo);
		if (!(new DocumentStateRepository())->isViewNamespaceCurrent($state)
			|| !$session->isActive() || !$token || !isset($vo['viewKey']) || (int)$session->getVersionId() !== (int)$versionId
			|| ($vo['viewKey'] === 'edit') !== (SharedSessionScope::version($state) === 1)
			|| $state['HOST_DOC_KEY'] !== HostDocumentKey::resolve($session)
			|| (int)$state['OBJECT_ID'] !== (int)$session->getObjectId()
			|| (int)$state['CONFLICTED'] !== 0 || (int)$state['EDIT_FENCE_STATE'] === 2
			|| ($session->isVersion() ? $sourceVersion !== null : (!is_string($sourceVersion)
				|| $sourceVersion !== ($vo[SharedOpenRequest::CONTEXT_KEY][$token]['body']['document']['source_version'] ?? null))))
		{
			return false;
		}
		$row = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('OPEN_TOKEN', $token)->fetch();
		return $row && SharedSessionScope::matchesViewBinding($session, $row)
			&& in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true)
			&& (int)$row['ACCESS_REVOKE_STATE'] === 0
			&& (!$row['ACCESS_EXPIRES_AT'] || $row['ACCESS_EXPIRES_AT']->getTimestamp() > time())
			&& Open\EntryAdmission::canRetainView($session, $row);
	}

	public static function hasSharedBindingRecord(DocumentSession $session): bool
	{
		if ((int)$session->getId() <= 0 || !SharedEditingSchema::isReady())
		{
			return false;
		}

		$rows = Models\PlatformSessionTable::getList([
			'select' => ['ACCESS_SOURCE_TYPE', 'PLATFORM_USER_ID', 'ACCESS_CONTEXT'],
			'filter' => ['=DOCUMENT_SESSION_ID' => (int)$session->getId()],
			'limit' => 50,
		])->fetchAll();
		foreach ($rows as $row)
		{
			if (($row['ACCESS_SOURCE_TYPE'] ?? null) !== null
				|| ($row['PLATFORM_USER_ID'] ?? null) !== null
				|| ($row['ACCESS_CONTEXT'] ?? null) !== null)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns 'internal-unified' or 'native' when the session has a matching v1 binding that
	 * requires own edit authorization, or null when no own edit authorization is required.
	 */
	public static function requiredOwnEditAuthorization(DocumentSession $session): ?string
	{
		$row = self::findMatchingBinding($session);
		if ($row === null || !SharedEditingAccess::allowsUnifiedLinkConfirmation($row['ACCESS_SOURCE_TYPE'] ?? null))
		{
			return null;
		}
		$access = SharedSessionScope::access($row);
		$confirmations = $access['context']['confirmationFingerprints'] ?? [];
		$hasUnifiedLinkFingerprint = is_array($confirmations) && array_key_exists('unifiedLink', $confirmations);
		if (($row['ACCESS_SOURCE_TYPE'] ?? null) === 'unified' && !$hasUnifiedLinkFingerprint)
		{
			$linkId = (int)($row['ACCESS_SOURCE_ID'] ?? 0);
			$link = $linkId > 0 ? \Bitrix\Disk\ExternalLink::loadById($linkId) : null;
			$opening = $link
				? \Bitrix\Disk\Internal\Service\UnifiedLink\ShortLinkOpening::resolve((string)$link->getShortCode())
				: null;
			if ($opening !== null
				&& (int)$opening->getExternalLink()->getId() === $linkId
				&& $opening->allowsEditBySource())
			{
				return null;
			}
		}

		return $hasUnifiedLinkFingerprint ? 'internal-unified' : 'native';
	}

	/**
	 * Resume an ambiguous live attempt of the same local session, or reserve a new one.
	 *
	 * The data of a success is ['openToken' => string, 'clientOrigin' => string|null]: the origin is
	 * the snapshot taken with the token, never the current setting.
	 *
	 * The participant ({@see self::PARTICIPANT_PATTERN}) names whose identity the open carries when several
	 * visitors share one local session, as the guests of a public link do: each of them resumes and is gated
	 * by its own latest attempt only. Without it the latest attempt of the whole session is the gate.
	 */
	public function beginOrResumeOpen(
		DocumentSession $session,
		string $hostDocKey,
		?string $participant = null,
		?int $shortLinkId = null,
		?string $confirmedClosedToken = null,
	): Result
	{
		return $this->reserveOpen(
			$session,
			$hostDocKey,
			static fn(DocumentSession $fresh): bool => $fresh->isActive(),
			participant: $participant,
			shortLinkId: $shortLinkId,
			confirmedClosedToken: $confirmedClosedToken,
		);
	}

	/**
	 * Reserve once before the HTTP retry loop. No network calls may run inside repository locks.
	 * An unresolved attempt of the session is resumed instead of competing with a new identity.
	 */
	public function beginOpen(DocumentSession $session, string $hostDocKey, ?string $participant = null): Result
	{
		return $this->reserveOpen(
			$session,
			$hostDocKey,
			static fn(DocumentSession $fresh): bool => !$fresh->isNonActive(),
			participant: $participant,
		);
	}

	/**
	 * The one reopen a trusted 409 open_session_closed grants: the owner issued by the finalization of the
	 * closed attempt is presented and consumed together with the new token.
	 */
	public function beginReopen(
		DocumentSession $session,
		string $hostDocKey,
		string $owner,
		?string $participant = null,
		?int $shortLinkId = null,
	): Result
	{
		return $this->reserveOpen(
			$session,
			$hostDocKey,
			static fn(DocumentSession $fresh): bool => $fresh->isActive(),
			$owner,
			$participant,
			$shortLinkId,
		);
	}

	/**
	 * Tells whether a repeated revoke of a legacy session of the same key and user is being sent, see
	 * VibeofficeSessionTerminationService::finishLegacySessions(): read under the lock of the document.
	 */
	private function isLegacyRevokeInFlight(DocumentSession $session, string $hostDocKey): bool
	{
		$rows = DocumentSessionTable::findDropRevokesInFlight((int)$session->getObjectId(), $session->getUserId());
		foreach ($rows as $row)
		{
			if ((int)$row['ID'] !== (int)$session->getId()
				&& HostDocumentKey::resolve(DocumentSession::buildFromArray($row)) === $hostDocKey)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param callable(DocumentSession): bool $isOpenable
	 */
	private function reserveOpen(
		DocumentSession $session,
		string $hostDocKey,
		callable $isOpenable,
		?string $owner = null,
		?string $participant = null,
		?int $shortLinkId = null,
		?string $confirmedClosedToken = null,
	): Result
	{
		if (isset(DocumentSessionManager::extractVoMetadata($session)['viewKey']) || !$session->getId()
			|| HostDocumentKey::resolve($session) !== $hostDocKey)
		{
			return $this->failure('Invalid Vibeoffice open binding.');
		}
		if ($participant !== null && preg_match(self::PARTICIPANT_PATTERN, $participant) !== 1)
		{
			return $this->failure('Invalid Vibeoffice open participant.');
		}

		$binding = $this->stateRepository->ensureSessionState($session);
		if (!$binding->isSuccess())
		{
			return $binding;
		}
		if ($session->isEdit())
		{
			$state = $this->stateRepository->getByKey($hostDocKey);
			if ($state && !$this->stateRepository->isInCurrentNamespace($state))
			{
				return $this->failure('Vibeoffice platform changed.', 'vibeoffice_namespace_changed');
			}
		}

		return $this->stateRepository->withLockedDocument(
			$hostDocKey,
			function (array $state) use (
				$session, $hostDocKey, $isOpenable, $owner, $participant, $shortLinkId, $confirmedClosedToken,
			): Result {
				if ((int)$state['SESSION_TYPE'] === DocumentSession::TYPE_EDIT && (int)$state['VERSION_ID'] === 0)
				{
					return $this->failure('A fresh editing admission is required.', self::ERROR_CODE_BUSY);
				}
				$query = DocumentSessionTable::query()->setSelect(['*'])->where('ID', $session->getId());
				$row = $this->fetchLocked($query);
				$fresh = $row ? DocumentSession::buildFromArray($row) : null;
				if (!$fresh || !$isOpenable($fresh) || HostDocumentKey::resolve($fresh) !== $hostDocKey)
				{
					return $this->failure('Vibeoffice session is no longer active.');
				}
				if (SharedSessionScope::version($state) === 0 && $this->isLegacyRevokeInFlight($fresh, $hostDocKey))
				{
					// the platform keeps one legacy grant per key and user: granted now, the revoke would end it
					return $this->failure('A revoke of the grant of the user is in flight.', self::ERROR_CODE_BUSY);
				}

				$vo = DocumentSessionManager::extractVoMetadata($fresh);
				if (OpenAttemptState::isFloorCorrupt($vo))
				{
					return $this->unresolved('Vibeoffice open attempt floor is unknown.');
				}
				$latest = $this->resolveLatestAttempt($vo, $participant);
				if ($latest === false)
				{
					return $this->unresolved('Vibeoffice open participants are unknown.');
				}
				if ($confirmedClosedToken !== null && ($latest['token'] ?? null) !== $confirmedClosedToken)
				{
					return $this->failure('The closed opening was already replaced.', OpenFailureCode::InProgress->value);
				}
				if ($this->canContinueAddressedOpen($fresh)
					&& ($latest['token'] ?? null) !== OpenAttemptState::readLastToken($vo))
				{
					return $this->unresolved('The closed opening belongs to another participant.');
				}
				$sessionId = (int)$fresh->getId();
				$sealRefusal = $this->checkSealedOpenForReservation(
					$hostDocKey, $sessionId, $vo, $participant, $shortLinkId,
				);
				if ($sealRefusal !== null)
				{
					return $sealRefusal;
				}
				$pending = $this->selectPending($hostDocKey, $sessionId, $vo, $participant, $shortLinkId);
				if ($owner === null && $latest !== null)
				{
					$recovered = $this->tryRecoverClosedOpen(
						$fresh, $hostDocKey, $vo, $latest, $pending, $participant, $shortLinkId,
					);
					if ($recovered !== null)
					{
						return $recovered;
					}
				}
				if ($confirmedClosedToken !== null)
				{
					return $this->unresolved('The closed opening could not be confirmed.');
				}
				$replacing = false;
				if ($pending)
				{
					if ($owner !== null || !$this->canReplaceExpiredUnsentOpen($fresh, $pending, $vo))
					{
						return $owner === null
							? $this->resumePendingOpen($fresh, $pending, $vo)
							: $this->unresolved('Vibeoffice reopen found an unresolved attempt.')
						;
					}
					$delete = PlatformSessionTable::delete($pending['ID']);
					if (!$delete->isSuccess())
					{
						return (new Result())->addErrors($delete->getErrors());
					}
					$replacing = true;
				}

				if ($replacing && ($latest['token'] ?? null) !== $pending['OPEN_TOKEN'])
				{
					return $this->unresolved('Vibeoffice open attempt is not resolved.');
				}
				$gate = $this->checkLastAttempt($vo, $owner, $latest);
				if (!$gate->isSuccess())
				{
					if ($replacing)
					{
						return $gate;
					}
					$bound = $owner === null && $latest !== null
						? $this->findBoundAttemptWithOutstandingSends($fresh, $hostDocKey, $vo, $latest, $shortLinkId)
						: null
					;

					if ($bound === null)
					{
						return $gate;
					}
					if ($bound['STATUS'] === PlatformSessionTable::STATUS_ACTIVE || $this->isAddressedOpenClosure($vo, $bound))
					{
						return $this->resumeBoundOpen($bound, $vo);
					}

					return $this->replaceTerminatedBoundOpen($fresh, $hostDocKey, $vo, $bound, $participant, $shortLinkId)
						?? $gate;
				}

				if ($owner !== null)
				{
					$generation = $this->validateOpenGeneration($fresh);
					if (!$generation->isSuccess())
					{
						return $generation;
					}
				}

				return $this->reserveNewOpen(
					$fresh, $hostDocKey, $vo, $gate->getData()['consume'], $participant, $shortLinkId,
					sessionRowLocked: $owner !== null,
				);
			},
		);
	}

	private function tryRecoverClosedOpen(
		DocumentSession $fresh,
		string $hostDocKey,
		array $vo,
		array $latest,
		?array $pending,
		?string $participant,
		?int $shortLinkId,
	): ?Result
	{
		$token = $latest['token'];
		if (
			$token === null
			|| $this->normalizeUuid($token) === null
			|| !$fresh->isActive()
			|| ($pending !== null && $pending['OPEN_TOKEN'] !== $token)
			|| !empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$token])
			|| $this->hasRecoveryOrLegacyTerminal($vo, $token)
			|| (
				(int)$fresh->getExternalLinkId() > 0
				&& ($participant === null || (OpenAttemptState::readParticipantMap($vo)[$participant] ?? null) !== $token)
			)
		)
		{
			return null;
		}

		$state = $this->readAttemptState($vo, $token);
		if (!$this->isRecoverableClosedState($state))
		{
			return null;
		}

		$binding = $this->fetchLocked(PlatformSessionTable::query()
			->setSelect([
				'ID', 'OPEN_TOKEN', 'STATUS', 'API_SESSION_ID', 'HOST_DOC_KEY', 'DOCUMENT_SESSION_ID',
				'CREATE_TIME', 'SHORT_LINK_ID', 'FINAL_SAVE_DELIVERY_ID', 'FINAL_SAVE_EDITOR_KEY',
			])
			->where('OPEN_TOKEN', $token));
		$isPending = $binding && $binding['STATUS'] === PlatformSessionTable::STATUS_PENDING
			&& $binding['API_SESSION_ID'] === null;
		if ($binding && (
			$binding['HOST_DOC_KEY'] !== $hostDocKey
			|| (int)$binding['DOCUMENT_SESSION_ID'] !== (int)$fresh->getId()
			|| (isset($binding['SHORT_LINK_ID']) ? (int)$binding['SHORT_LINK_ID'] : null) !== $shortLinkId
			|| (!$isPending && (
				!in_array($binding['STATUS'], [
					PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED,
				], true)
				|| $this->normalizeUuid($binding['API_SESSION_ID']) === null
			))
		))
		{
			return $this->unresolved('Vibeoffice closed open binding does not match.');
		}
		if ($state['outstanding'] > 0)
		{
			if (!$binding)
			{
				return $this->unresolved('Vibeoffice closed open binding is missing.');
			}
			if (
				!$binding['CREATE_TIME'] instanceof DateTime
				|| time() - $binding['CREATE_TIME']->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS
			)
			{
				return $this->expiredAttemptRefusal($binding, $binding['STATUS'], $vo);
			}
		}

		if ($binding && $this->isAddressedOpenClosure($vo, $binding))
		{
			$save = $this->checkAddressedOpenSave($fresh, $binding);
			if (!$save->isSuccess())
			{
				return $save;
			}
		}
		$generation = $this->validateOpenGeneration($fresh);
		if (!$generation->isSuccess())
		{
			return $generation;
		}
		if ($isPending)
		{
			$delete = PlatformSessionTable::delete($binding['ID']);
			if (!$delete->isSuccess())
			{
				return (new Result())->addErrors($delete->getErrors());
			}
		}

		return $this->reserveNewOpen(
			$fresh, $hostDocKey, $vo, $token, $participant, $shortLinkId,
			$state['outstanding'], sessionRowLocked: true,
		);
	}

	private function checkAddressedOpenSave(DocumentSession $session, array $row): Result
	{
		if ($row['FINAL_SAVE_DELIVERY_ID'] !== null)
		{
			$save = (new RecoverySaveState())->resolve(
				$session, $row['API_SESSION_ID'],
				static fn(?int $shortLinkId): bool => $shortLinkId === null,
				$row['FINAL_SAVE_EDITOR_KEY'],
			);
			if (($save['state'] ?? null) === 'refused')
			{
				return $this->failure('Vibeoffice could not save the document.', OpenFailureCode::SaveRefused->value);
			}
			if (($save['state'] ?? null) !== 'applied')
			{
				return $this->failure('Waiting for the final save.', OpenFailureCode::InProgress->value);
			}
		}
		if ($session->isEdit() && DeliveryTable::query()->setSelect(['ID'])
			->where('HOST_DOC_KEY', $row['HOST_DOC_KEY'])
			->where('EVENT', WebhookProcessor::EVENT_SAVED)
			->whereIn('STATUS', [DeliveryTable::STATUS_PENDING, DeliveryTable::STATUS_STAGED])
			->setLimit(1)->fetch())
		{
			return $this->failure('Waiting for the final save.', OpenFailureCode::InProgress->value);
		}

		return new Result();
	}

	private function isRecoverableClosedState(mixed $state): bool
	{
		return OpenAttemptState::isValid($state)
			&& $state['stop']
			&& $state['candidate'] === OpenAttemptState::CANDIDATE_CLOSED
			&& $state['fingerprint'] !== null
			&& !$state['consumed']
			&& ($state['finalized'] ? is_string($state['owner']) : $state['outstanding'] > 0)
		;
	}

	private function hasRecoveryOrLegacyTerminal(array $vo, string $token): bool
	{
		$recoveries = array_key_exists('openRecovery', $vo) ? $vo['openRecovery'] : [];
		if (!is_array($recoveries) || ($vo['legacyTerminalTokens'][$token] ?? false) === true)
		{
			return true;
		}
		if (!array_key_exists($token, $recoveries))
		{
			return false;
		}
		$recovery = $recoveries[$token];

		return !is_array($recovery)
			|| !in_array($recovery['status'] ?? null, ['reserved', 'admitted'], true)
			|| ($recovery['legacyTerminal'] ?? false) === true
		;
	}

	private function validateOpenGeneration(DocumentSession $session): Result
	{
		if (!$this->stateRepository->isCurrentOpenGeneration($session))
		{
			return $this->failure('Vibeoffice open generation changed.', 'open_identity_mismatch');
		}

		return new Result();
	}

	/** A success can make the sealed attempt active before the seal is recorded. */
	private function checkSealedOpenForReservation(
		string $hostDocKey,
		int $sessionId,
		array $vo,
		?string $participant,
		?int $shortLinkId,
	): ?Result
	{
		$sealed = $vo[OpenAttemptState::SEALED_TOKENS_KEY] ?? [];
		if (!is_array($sealed) || $sealed === [])
		{
			return null;
		}
		if ($participant !== null)
		{
			$otherParticipants = OpenAttemptState::readParticipantMap($vo) ?? [];
			unset($otherParticipants[$participant]);
			$sealed = array_diff_key($sealed, OpenAttemptState::participantTokenSet($otherParticipants));
		}
		$tokens = array_keys(array_filter($sealed, static fn(mixed $value): bool => $value === true));
		if ($tokens === [])
		{
			return null;
		}
		$row = $this->fetchLocked(PlatformSessionTable::query()
			->setSelect(['OPEN_TOKEN'])
			->where('HOST_DOC_KEY', $hostDocKey)
			->where('DOCUMENT_SESSION_ID', $sessionId)
			->where('SHORT_LINK_ID', $shortLinkId)
			->whereIn('OPEN_TOKEN', $tokens)
			->setOrder(['ID' => 'DESC'])
			->setLimit(1));

		return $row === null ? null : $this->sealedOpenRefusal($vo, $row['OPEN_TOKEN']);
	}

	/**
	 * The pending attempt the open resumes: without a participant the latest one of the session; with it
	 * the own latest attempt of the participant, else an attempt no participant is known for (legacy).
	 * Pending attempts of other participants are theirs alone. Each of them is a single locked row. A pending
	 * row above the floor of the session whose state was given up by the bound is never resumed.
	 */
	private function selectPending(
		string $hostDocKey,
		int $sessionId,
		array $vo,
		?string $participant,
		?int $shortLinkId,
	): ?array
	{
		$floor = OpenAttemptState::readFloor($vo);
		$query = static fn(): Query => PlatformSessionTable::query()
			->setSelect(['ID', 'OPEN_TOKEN', 'CREATE_TIME', 'API_SESSION_ID'])
			->where('HOST_DOC_KEY', $hostDocKey)
			->where('DOCUMENT_SESSION_ID', $sessionId)
			->where('SHORT_LINK_ID', $shortLinkId)
			->where('STATUS', PlatformSessionTable::STATUS_PENDING)
			->whereNotNull('OPEN_TOKEN')
			->setOrder(['ID' => 'DESC'])
			->setLimit(1)
		;
		if ($participant === null)
		{
			$latest = $query();
			if ($floor !== null)
			{
				$resumable = Query::filter()->logic('or')->where('ID', '<', $floor);
				$stated = array_map('strval', array_keys(OpenAttemptState::readMap($vo) ?? []));
				if ($stated !== [])
				{
					$resumable->whereIn('OPEN_TOKEN', $stated);
				}
				$latest->where($resumable);
			}

			return $this->fetchLocked($latest);
		}
		$participants = OpenAttemptState::readParticipantMap($vo) ?? [];
		$own = $participants[$participant] ?? null;
		if (is_string($own) && $own !== '')
		{
			$row = $this->fetchLocked($query()->where('OPEN_TOKEN', $own));
			if ($row)
			{
				return $row;
			}
		}
		$legacy = $query();
		if ($floor !== null)
		{
			$legacy->where('ID', '<', $floor);
		}
		$known = array_map('strval', array_keys(OpenAttemptState::participantTokenSet($participants)));
		if ($known !== [])
		{
			$legacy->whereNotIn('OPEN_TOKEN', $known);
		}

		return $this->fetchLocked($legacy);
	}

	private function canReplaceExpiredUnsentOpen(DocumentSession $fresh, array $pending, array $vo): bool
	{
		if (
			!$fresh->isActive()
			|| $pending['API_SESSION_ID'] !== null
			|| !empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$pending['OPEN_TOKEN']])
			|| !$pending['CREATE_TIME'] instanceof DateTime
			|| time() - $pending['CREATE_TIME']->getTimestamp() < self::OPEN_TOKEN_MAX_AGE_SECONDS
		)
		{
			return false;
		}
		$attempts = OpenAttemptState::readMap($vo);
		$state = $attempts[(string)$pending['OPEN_TOKEN']] ?? null;
		return OpenAttemptState::isUnsent($state);
	}

	/**
	 * The latest attempt the gate of the open checks: the own latest attempt of a known participant; for a
	 * participant new to the session nothing (null) when the latest attempt of the session is another
	 * participant's, the latest attempt of the session otherwise. False when the participants are unknown.
	 *
	 * @return array{token: ?string, present: bool}|false|null
	 */
	private function resolveLatestAttempt(array $vo, ?string $participant): array|false|null
	{
		$session = [
			'token' => OpenAttemptState::readLastToken($vo),
			'present' => array_key_exists(DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY, $vo),
		];
		if ($participant === null)
		{
			return $session;
		}
		$participants = OpenAttemptState::readParticipantMap($vo);
		if ($participants === null)
		{
			return false;
		}
		if (array_key_exists($participant, $participants))
		{
			$token = $participants[$participant];

			return ['token' => is_string($token) && $token !== '' ? $token : null, 'present' => true];
		}

		$known = OpenAttemptState::participantTokenSet($participants);

		return $session['token'] !== null && isset($known[$session['token']])
			? null
			: $session
		;
	}

	/**
	 * Gate of the latest attempt, checked before any new identity even when no pending row is left: its
	 * debt, its stop and its reopen owner cannot be bypassed. The data names the token whose owner (or
	 * expired finalization) the new reservation consumes.
	 *
	 * @param array{token: ?string, present: bool}|null $latest null for a participant new to the session
	 */
	private function checkLastAttempt(array $vo, ?string $owner, ?array $latest): Result
	{
		$map = OpenAttemptState::readMap($vo);
		$lastToken = $latest['token'] ?? null;
		$hasLastKey = $latest['present'] ?? false;
		if (!$hasLastKey && $map !== null)
		{
			return $owner === null
				? (new Result())->setData(['consume' => null])
				: $this->unresolved('Vibeoffice reopen owner is unknown.')
			;
		}
		$state = $map !== null && $lastToken !== null ? ($map[$lastToken] ?? null) : null;
		$recoveries = $vo['openRecovery'] ?? [];
		$hasRecovery = is_array($recoveries) && $lastToken !== null && array_key_exists($lastToken, $recoveries);
		$recovery = $hasRecovery ? $recoveries[$lastToken] : null;
		$blocked = $this->unsupportedRecoveryFailure($vo, $lastToken);
		if ($blocked !== null)
		{
			return $blocked;
		}
		if (
			!OpenAttemptState::isValid($state)
			|| $state['outstanding'] > 0
			|| ($state['stop'] && !$state['finalized'])
			|| !is_array($recoveries)
			|| ($hasRecovery && (!is_array($recovery)
				|| !in_array($recovery['status'] ?? null, ['reserved', 'admitted', 'resumed', 'restarted', 'closed'], true)))
		)
		{
			return $this->unresolved('Vibeoffice open attempt is not resolved.');
		}
		if (!$state['finalized'])
		{
			return $owner === null
				? (new Result())->setData(['consume' => null])
				: $this->unresolved('Vibeoffice reopen owner is unknown.')
			;
		}
		if ($state['consumed'])
		{
			return $this->unresolved('Vibeoffice open attempt was already reopened.');
		}
		if ($state['candidate'] === OpenAttemptState::CANDIDATE_CLOSED)
		{
			return $owner !== null && $state['owner'] !== null && hash_equals($state['owner'], $owner)
				? (new Result())->setData(['consume' => $lastToken])
				: $this->unresolved('Vibeoffice reopen belongs to another caller.')
			;
		}

		// A remote expiry ends the call that saw it; only the next independent open takes the owner.
		return $owner === null
			? (new Result())->setData(['consume' => $lastToken])
			: $this->unresolved('Vibeoffice reopen owner is unknown.')
		;
	}

	/**
	 * The outcome of a sent token is unknown, so the token is kept for good: a replay before the
	 * local budget runs out repeats its snapshot, after it the open is refused without a new identity.
	 */
	private function resumePendingOpen(DocumentSession $fresh, array $pending, array $vo): Result
	{
		$token = (string)$pending['OPEN_TOKEN'];
		$this->rememberTokenSessionId($token, (int)$fresh->getId());
		$seal = $this->sealedOpenRefusal($vo, $token);
		if ($seal !== null)
		{
			return $seal;
		}

		if (
			$pending['CREATE_TIME'] instanceof DateTime
			&& time() - $pending['CREATE_TIME']->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS
		)
		{
			return $this->expiredAttemptRefusal($pending, PlatformSessionTable::STATUS_PENDING, $vo);
		}

		$blocked = $this->unsupportedRecoveryFailure($vo, $token);
		if ($blocked !== null)
		{
			return $blocked;
		}
		$state = $this->readAttemptState($vo, $token);
		if ($state === false || (is_array($state) && $state['stop']))
		{
			return $this->attemptRefusal(
				'Vibeoffice open attempt is stopped or its state is unknown.',
				self::ERROR_CODE_OPEN_UNRESOLVED,
				$state === false ? 'attempt_state_unknown' : 'attempt_stopped',
				PlatformSessionTable::STATUS_PENDING,
				$state,
			);
		}
		$origins = $vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? null;
		$origin = is_array($origins) && is_string($origins[$token] ?? null) ? $origins[$token] : null;

		return (new Result())->setData(['openToken' => $token, 'clientOrigin' => $origin]);
	}

	/** Finds the platform binding of the latest local attempt that still owes sends. */
	private function findBoundAttemptWithOutstandingSends(
		DocumentSession $fresh,
		string $hostDocKey,
		array $vo,
		array $latest,
		?int $shortLinkId,
	): ?array
	{
		$token = $latest['token'];
		$state = $token === null ? false : $this->readAttemptState($vo, $token);
		if (
			!is_array($state)
			|| $state['outstanding'] === 0
			|| $state['stop']
			|| $state['finalized']
			|| $state['fingerprint'] === null
		)
		{
			return null;
		}
		$row = $this->fetchLocked(PlatformSessionTable::query()
			->setSelect(['ID', 'STATUS', 'OPEN_TOKEN', 'CREATE_TIME', 'API_SESSION_ID', 'DOCUMENT_SESSION_ID'])
			->where('OPEN_TOKEN', $token)
			->where('HOST_DOC_KEY', $hostDocKey)
			->where('DOCUMENT_SESSION_ID', $fresh->getId())
			->where('SHORT_LINK_ID', $shortLinkId)
			->whereNotNull('API_SESSION_ID')
			->whereIn('STATUS', [PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED]));

		return $row ?: null;
	}

	private function replaceTerminatedBoundOpen(
		DocumentSession $session,
		string $hostDocKey,
		array $vo,
		array $binding,
		?string $participant,
		?int $shortLinkId,
	): ?Result
	{
		$token = $binding['OPEN_TOKEN'];
		if (
			$this->normalizeUuid($binding['API_SESSION_ID']) === null
			|| !$binding['CREATE_TIME'] instanceof DateTime
			|| time() - $binding['CREATE_TIME']->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS
			|| ((int)$session->getExternalLinkId() > 0 && $participant === null)
			|| $this->hasRecoveryOrLegacyTerminal($vo, $token)
		)
		{
			return null;
		}

		$generation = $this->validateOpenGeneration($session);
		if (!$generation->isSuccess())
		{
			return $generation;
		}

		$attempt = $this->readAttemptState($vo, $token);

		return $this->reserveNewOpen(
			$session, $hostDocKey, $vo, $token, $participant, $shortLinkId,
			$attempt['outstanding'], sessionRowLocked: true, terminatedBinding: true,
		);
	}

	/**
	 * Replays the bound token with its own snapshot: the same identity, the same local budget as a pending
	 * replay, and every send is admitted against the fingerprint of the first one.
	 */
	private function resumeBoundOpen(array $bound, array $vo): Result
	{
		if (
			!$bound['CREATE_TIME'] instanceof DateTime
			|| time() - $bound['CREATE_TIME']->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS
		)
		{
			return $this->expiredAttemptRefusal(
				$bound,
				$bound['STATUS'],
				$vo,
				replaceable: $bound['STATUS'] === PlatformSessionTable::STATUS_ACTIVE,
			);
		}
		$token = (string)$bound['OPEN_TOKEN'];
		$this->rememberTokenSessionId($token, (int)$bound['DOCUMENT_SESSION_ID']);
		$origins = $vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? null;
		$origin = is_array($origins) && is_string($origins[$token] ?? null) ? $origins[$token] : null;
		$addressed = $this->isAddressedOpenClosure($vo, $bound);
		$replay = $vo[self::OPEN_REPLAY_BODY] ?? null;

		return (new Result())->setData([
			'openToken' => $token,
			'clientOrigin' => $origin,
			'addressedCloseReplay' => $addressed,
			'replayBody' => $addressed && ($replay['token'] ?? null) === $token ? ($replay['body'] ?? null) : null,
		]);
	}

	/** Reserves a new identity only within the repository's own durable admission transaction. */
	public function reserveSharedOpenLocked(DocumentSession $session, array $state, array $access): Result
	{
		$key = (string)($state['HOST_DOC_KEY'] ?? '');
		if (!$this->stateRepository->isSharedAdmissionLocked($key, $access)
			|| (int)($state['EDIT_SCOPE_VERSION'] ?? 0) !== 1
			|| (int)($state['OBJECT_ID'] ?? 0) !== (int)$session->getObjectId()
			|| !$session->isEdit() || $session->isVersion() || !$session->isActive()
			|| HostDocumentKey::resolve($session) !== $key)
		{
			return $this->failure('A durable editing admission is required.', self::ERROR_CODE_BUSY);
		}
		$fresh = $this->fetchLockedSession((int)$session->getId());
		if (!$fresh || HostDocumentKey::resolve($fresh) !== $key)
		{
			return $this->failure('Invalid editing channel.');
		}
		$vo = DocumentSessionManager::extractVoMetadata($fresh);
		$participant = $access['contextHash'];
		$latest = $this->resolveLatestAttempt($vo, $participant);
		if ($latest === false || OpenAttemptState::isFloorCorrupt($vo))
		{
			return $this->unresolved('Vibeoffice open participants are unknown.');
		}
		$gate = $this->checkLastAttempt($vo, null, $latest);
		if (!$gate->isSuccess())
		{
			return $gate;
		}
		if (!SharedEditingUsage::isPersisted())
		{
			return $this->failure('Could not persist editing maintenance state.', self::ERROR_CODE_BUSY);
		}
		$subject = 'vp1_' . bin2hex(random_bytes(16));
		$expiresAt = $access['expiresAt'];
		if ($expiresAt !== null)
		{
			$expiresAt = clone $expiresAt;
			$expiresAt->setTimeZone(new \DateTimeZone('UTC'));
		}
		$reserved = $this->reserveNewOpen(
			$fresh,
			$key,
			$vo,
			$gate->getData()['consume'],
			$participant,
			shortLinkId: null,
			identity: [
				'PLATFORM_USER_ID' => $subject, 'ACTOR_USER_ID' => $access['actorUserId'],
				'ACCESS_SOURCE_TYPE' => $access['sourceType'], 'ACCESS_SOURCE_ID' => $access['sourceId'],
				'ACCESS_CONTEXT_HASH' => $access['contextHash'],
				'ACCESS_CONTEXT' => \Bitrix\Main\Web\Json::encode($access['context']),
				'ACCESS_EXPIRES_AT' => $expiresAt, 'ACCESS_REVOKE_STATE' => 0,
			],
		);
		if ($reserved->isSuccess())
		{
			$reserved->setData($reserved->getData() + ['subject' => $subject]);
		}
		return $reserved;
	}

	private function reserveNewOpen(
		DocumentSession $fresh,
		string $hostDocKey,
		array $vo,
		?string $consume,
		?string $participant,
		?int $shortLinkId,
		?int $closedRecoveryOutstanding = null,
		bool $sessionRowLocked = false,
		array $identity = [],
		bool $terminatedBinding = false,
	): Result
	{
		$liveRows = $this->findAttemptRows(array_keys(OpenAttemptState::readMap($vo) ?? []), $fresh->isView());
		$liveTokens = array_keys(array_filter($liveRows,
			static fn(array $row): bool => $row['STATUS'] !== PlatformSessionTable::STATUS_TERMINATED));
		$evictableTokens = $fresh->isView()
			? array_keys(OpenAttemptState::readMap($vo) ?? [])
			: array_keys($liveRows);
		$refusal = null;
		$evicted = [];
		$origin = $this->getClientOriginProvider()->getOrigin();
		$token = UuidGenerator::generateV4();
		$add = PlatformSessionTable::add($identity + [
			'HOST_DOC_KEY' => $hostDocKey,
			'DOCUMENT_SESSION_ID' => $fresh->getId(),
			'SHORT_LINK_ID' => $shortLinkId,
			'OPEN_TOKEN' => $token,
			'STATUS' => PlatformSessionTable::STATUS_PENDING,
		]);
		if (!$add->isSuccess())
		{
			return (new Result())->addErrors($add->getErrors());
		}
		// A failed snapshot fails the whole reservation: the transaction drops the row with it.
		$manager = new DocumentSessionManager();
		if (!$manager->persistClientOriginSnapshot($fresh, $token, $origin, $sessionRowLocked))
		{
			return $this->failure('Could not persist Vibeoffice origin snapshot.', self::ERROR_CODE_BUSY);
		}
		$rowId = (int)$add->getId();
		$recorded = $manager->persistOpenAttemptTransition(
			$fresh,
			function (array $vo) use (
				$token,
				$rowId,
				$consume,
				$participant,
				$closedRecoveryOutstanding,
				$terminatedBinding,
				$liveTokens,
				$evictableTokens,
				$fresh,
				&$refusal,
				&$evicted,
			): ?array {
				$evicted = [];
				$map = OpenAttemptState::readMap($vo);
				$participants = OpenAttemptState::readParticipantMap($vo);
				if ($map === null || $participants === null || array_key_exists($token, $map))
				{
					return null;
				}
				if ($consume !== null)
				{
					$previous = $map[$consume] ?? null;
					if (
						!OpenAttemptState::isValid($previous)
						|| $previous['consumed']
						|| ($this->resolveLatestAttempt($vo, $participant)['token'] ?? null) !== $consume
					)
					{
						return null;
					}
					if ($closedRecoveryOutstanding !== null)
					{
						$canRecover = $terminatedBinding ? !$previous['stop'] : $this->isRecoverableClosedState($previous);
						if (
							!$canRecover
							|| $previous['outstanding'] !== $closedRecoveryOutstanding
							|| $this->hasRecoveryOrLegacyTerminal($vo, $consume)
						)
						{
							return null;
						}
						$previous['outstanding'] = 0;
						$previous['stop'] = true;
						$previous['finalized'] = true;
					}
					elseif (!$previous['finalized'])
					{
						return null;
					}
					$previous['consumed'] = true;
					$map[$consume] = $previous;
				}
				$map[$token] = OpenAttemptState::create();
				if ($participant !== null)
				{
					$participants[$participant] = $token;
				}

				// The attempt consumed right now stays readable until the next reservation.
				$kept = $liveTokens;
				if ($consume !== null)
				{
					$kept[] = $consume;
				}
				if (!array_key_exists(DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPT_FLOOR_KEY, $vo))
				{
					$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPT_FLOOR_KEY] = $rowId;
				}
				elseif (OpenAttemptState::isFloorCorrupt($vo))
				{
					$refusal = 'Vibeoffice open attempt floor is unknown.';

					return null;
				}
				$vo = $this->boundAttempts(
					$this->pruneResolvedAttempts($vo, $map, $participants, $token, $kept),
					array_diff($evictableTokens, [$token, $consume]),
					$evicted,
					$fresh->isView(),
				);
				if ($vo === null)
				{
					$refusal = 'Vibeoffice local session holds too many unresolved open attempts.';
				}
				else
				{
					unset($vo[self::OPEN_REPLAY_BODY]);
					if (is_array($vo[self::ADDRESSED_CLOSE] ?? null))
					{
						$vo[self::ADDRESSED_CLOSE] = array_intersect_key(
							$vo[self::ADDRESSED_CLOSE], $vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY],
						);
						unset($vo[self::ADDRESSED_CLOSE][$consume]);
					}
				}

				return $vo;
			},
			sessionRowLocked: $sessionRowLocked,
		);
		if ($refusal !== null)
		{
			return $this->unresolved($refusal);
		}
		if (!$recorded)
		{
			return $this->failure('Could not persist Vibeoffice open attempt state.', self::ERROR_CODE_BUSY);
		}
		// The rows were locked by findAttemptRows after the session row, so the deletion takes no new lock.
		foreach ($evicted as $evictedToken)
		{
			$evictedRow = $liveRows[$evictedToken] ?? null;
			if ($evictedRow === null || $evictedRow['STATUS'] !== PlatformSessionTable::STATUS_PENDING)
			{
				continue;
			}
			$delete = PlatformSessionTable::delete($evictedRow['ID']);
			if (!$delete->isSuccess())
			{
				return (new Result())->addErrors($delete->getErrors());
			}
		}

		$this->rememberTokenSessionId($token, (int)$fresh->getId());

		$data = ['openToken' => $token, 'clientOrigin' => $origin];
		if ($closedRecoveryOutstanding !== null)
		{
			$data['closedRecoveryOutstanding'] = $closedRecoveryOutstanding;
		}

		return (new Result())->setData($data);
	}

	/**
	 * Writes the new latest attempt and drops attempts nothing can reach any more, so the vo metadata stays
	 * bounded by what is still alive: an attempt without debt, stop or owner pending, that is neither the
	 * latest of the session or of a participant nor held by a pending or active registry row, goes together
	 * with its origin snapshot. A participant whose latest attempt is resolved that way is forgotten: its
	 * next open is a new identity, as it would be anyway. Anything unknown or in debt stays.
	 *
	 * @param string[] $liveTokens tokens of pending and active registry rows, and any other token to keep
	 */
	private function pruneResolvedAttempts(
		array $vo,
		array $map,
		array $participants,
		string $token,
		array $liveTokens,
	): array
	{
		$live = array_fill_keys($liveTokens, true);
		$live[$token] = true;
		$recoveries = array_key_exists('openRecovery', $vo) ? $vo['openRecovery'] : [];
		$isResolved = static fn(mixed $attempt): bool => !isset($live[$attempt])
			&& empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$attempt])
			&& OpenAttemptState::isValid($map[$attempt] ?? null)
			&& !OpenAttemptState::hasDebt($map[$attempt])
			&& (!$map[$attempt]['finalized'] || $map[$attempt]['consumed'])
			&& is_array($recoveries)
			&& (!array_key_exists($attempt, $recoveries)
				|| !OpenAttemptState::hasUnfinishedRecovery(['openRecovery' => [$attempt => $recoveries[$attempt]]]))
		;
		foreach ($participants as $participant => $attempt)
		{
			if (is_string($attempt) && $isResolved($attempt))
			{
				unset($participants[$participant]);
			}
		}
		$kept = $live + array_fill_keys(array_filter($participants, 'is_string'), true);
		$origins = $vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? null;
		foreach (array_keys($map) as $attempt)
		{
			$attempt = (string)$attempt;
			if (!isset($kept[$attempt]) && $isResolved($attempt))
			{
				unset($map[$attempt]);
				unset($vo['openRecovery'][$attempt]);
				if (is_array($origins))
				{
					unset($origins[$attempt]);
				}
			}
		}

		if (isset($vo['legacyTerminalTokens']) && is_array($vo['legacyTerminalTokens']))
		{
			$vo['legacyTerminalTokens'] = array_intersect_key($vo['legacyTerminalTokens'], $map + $live);
			if ($vo['legacyTerminalTokens'] === [])
			{
				unset($vo['legacyTerminalTokens']);
			}
		}
		$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY] = $map;
		$vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY] = $token;
		$participantsKey = DocumentSessionManager::CONTEXT_VO_PARTICIPANT_OPEN_TOKENS_KEY;
		if ($participants !== [] || array_key_exists($participantsKey, $vo))
		{
			$vo[$participantsKey] = $participants;
		}
		if (is_array($origins))
		{
			$vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] = $origins;
		}

		return $vo;
	}

	/**
	 * Keeps at most {@see self::MAX_OPEN_ATTEMPTS} attempt states. Over the bound the oldest states without
	 * debt go first, with the participants they are the latest attempt of: such a state owes no send, and its
	 * participant opens with a new identity. The caller drops the pending row of a state given up that way: no
	 * send of it is outstanding, so it protects nothing. A consumed closure with no latest pointer can
	 * also be dropped, keeping any UUID binding. Editing attempts with debt are retained. A VIEW
	 * may evict old visitor attempts, including debt, once their recovery lease is no longer active.
	 *
	 * @param string[] $evictable tokens of pending/active rows, and terminated rows for VIEW
	 * @param string[] $evicted receives the tokens whose states were given up
	 */
	private function boundAttempts(array $vo, array $evictable, array &$evicted = [], bool $view = false): ?array
	{
		$map = $vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY];
		if (count($map) <= self::MAX_OPEN_ATTEMPTS
			&& strlen(json_encode($vo, JSON_THROW_ON_ERROR)) <= self::MAX_OPEN_CONTEXT_BYTES)
		{
			return $vo;
		}
		$evictable = array_fill_keys($evictable, true);
		$participantsKey = DocumentSessionManager::CONTEXT_VO_PARTICIPANT_OPEN_TOKENS_KEY;
		$participants = is_array($vo[$participantsKey] ?? null) ? $vo[$participantsKey] : [];
		$byToken = [];
		foreach ($participants as $participant => $attempt)
		{
			if (is_string($attempt))
			{
				$byToken[$attempt][] = $participant;
			}
		}
		$origins = $vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? null;
		$fits = static function () use (&$vo, &$map, &$participants, &$origins, $participantsKey): bool {
			$bounded = $vo;
			$bounded[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY] = $map;
			$bounded[$participantsKey] = $participants;
			if (is_array($origins))
			{
				$bounded[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] = $origins;
			}
			return count($map) <= self::MAX_OPEN_ATTEMPTS
				&& strlen(json_encode($bounded, JSON_THROW_ON_ERROR)) <= self::MAX_OPEN_CONTEXT_BYTES;
		};
		$ordered = array_keys($map);
		if ($view)
		{
			usort($ordered, static fn($a, $b): int =>
				($vo['openRecovery'][$a]['updatedAt'] ?? 0) <=> ($vo['openRecovery'][$b]['updatedAt'] ?? 0));
		}
		foreach ($ordered as $attempt)
		{
			if ($fits())
			{
				break;
			}
			$attempt = (string)$attempt;
			$state = $map[$attempt];
			if (!OpenAttemptState::isValid($state)
				|| !empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$attempt])
				|| (!$view && OpenAttemptState::hasDebt($state))
				|| ($view && ($vo['openRecovery'][$attempt]['leaseUntil'] ?? 0) > time()))
			{
				continue;
			}
			$canDropClosed = $state['candidate'] === OpenAttemptState::CANDIDATE_CLOSED
				&& $state['finalized']
				&& $state['consumed']
				&& !isset($byToken[$attempt])
				&& $attempt !== OpenAttemptState::readLastToken($vo);
			if (!$canDropClosed && (!isset($evictable[$attempt])
				|| (!$view && ($state['stop'] || ($state['finalized'] && !$state['consumed'])))))
			{
				continue;
			}
			unset($map[$attempt]);
			unset($vo['openRecovery'][$attempt], $vo['legacyTerminalTokens'][$attempt]);
			if (($vo['legacyTerminalTokens'] ?? null) === [])
			{
				unset($vo['legacyTerminalTokens']);
			}
			if (($vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY] ?? null) === $attempt)
			{
				unset($vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY]);
			}
			$evicted[] = $attempt;
			if (is_array($origins))
			{
				unset($origins[$attempt]);
			}
			foreach ($byToken[$attempt] ?? [] as $participant)
			{
				unset($participants[$participant]);
			}
		}
		if (!$fits())
		{
			return null;
		}
		$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY] = $map;
		if (array_key_exists($participantsKey, $vo))
		{
			$vo[$participantsKey] = $participants;
		}
		if (is_array($origins))
		{
			$vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] = $origins;
		}

		return $vo;
	}

	/**
	 * Locked registry rows (ID and STATUS) by token; terminated rows may participate in the VIEW limit.
	 *
	 * @param array<int|string> $tokens
	 * @return array<string, array>
	 */
	private function findAttemptRows(array $tokens, bool $includeTerminated = false): array
	{
		$tokens = array_values(array_filter(array_map('strval', $tokens), static fn(string $t): bool => $t !== ''));
		$statuses = [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE];
		if ($includeTerminated)
		{
			$statuses[] = PlatformSessionTable::STATUS_TERMINATED;
		}
		$live = [];
		foreach (array_chunk($tokens, 500) as $chunk)
		{
			$rows = $this->queryLocked(PlatformSessionTable::query()
				->setSelect(['ID', 'OPEN_TOKEN', 'STATUS'])
				->whereIn('OPEN_TOKEN', $chunk)
				->whereIn('STATUS', $statuses));
			foreach ($rows as $row)
			{
				$live[(string)$row['OPEN_TOKEN']] = $row;
			}
		}

		return $live;
	}

	/**
	 * Admits one send of the token: under the document lock the attempt must still be pending, inside its
	 * local budget and not stopped; the first send binds the fingerprint, every later one must repeat it
	 * while a send is outstanding or the token is bound. A pending attempt without debt rebinds it.
	 * The outstanding counter is committed before the caller may touch the network.
	 */
	/** Restores the committed admission and fixes the first wire body before any send right. */
	public function prepareViewOpen(DocumentSession $session, array $body, ?string $expectedId): Result
	{
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->failure('An opening requires its own transaction.', self::ERROR_CODE_BUSY);
		}
		$key = HostDocumentKey::resolve($session);
		return $this->stateRepository->withLockedDocument($key, function (array $state) use (
			$session, $body, $expectedId, $key,
		): Result {
			$fresh = $this->fetchLockedSession((int)$session->getId());
			$entry = $this->viewEntry?->refresh();
			if (!$fresh || !$entry || !$fresh->isView() || !$entry->matches($fresh)
				|| $fresh->getExternalHash() !== $session->getExternalHash() || HostDocumentKey::resolve($fresh) !== $key
				|| ($body['grant']['mode'] ?? null) !== 'view')
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			}
			$vo = DocumentSessionManager::extractVoMetadata($fresh);
			$shared = SharedSessionScope::version($state) === 1;
			if (!in_array(SharedSessionScope::version($state), [0, 1], true) || !isset($vo['viewEntry'])
				|| $shared !== (($vo['viewKey'] ?? null) === 'edit')
				|| (int)$state['OBJECT_ID'] !== (int)$fresh->getObjectId()
				|| ($shared && !HostDocumentKey::matchesSharedEditScope($state, $key)))
			{
				return $this->failure('Invalid viewing document.');
			}
			$token = OpenAttemptState::readLastToken($vo);
			if ($expectedId !== null && $expectedId !== $token)
			{
				return $this->failure('The opening reservation changed.', 'open_identity_mismatch');
			}
			if ($token === null)
			{
				$fileId = (int)$state['EXPECTED_FILE_ID'];
				$source = $fresh->isVersion()
					? Filters\EgressUrlSignatureCheck::versionSourceVersion((int)$fresh->getVersionId(), $fileId)
					: Filters\EgressUrlSignatureCheck::sourceVersion($fileId, (int)$state['EXPECTED_CONTENT_VERSION']);
				if (($body['document']['source_version'] ?? null) !== $source)
				{
					return $this->failure('The viewing source changed.', OpenFailureCode::SOURCE_CHANGED);
				}
				if (OpenAttemptState::isFloorCorrupt($vo) || !empty($vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY]))
				{
					return $this->unresolved('Invalid viewing reservation.');
				}
				$linkId = (int)$entry->link?->getId();
				$type = $linkId ? ($entry->shortLink ? 'unified' : 'external') : ($entry->attachment ? 'attached' : 'internal');
				$context = [
					'grantMode' => 'view', 'sourceObjectId' => (int)$entry->file->getId(), 'entry' => $vo['viewEntry'],
					'key' => $vo['viewKey'], 'channel' => $entry->channel, 'sourceType' => $type,
					'objectId' => (int)$fresh->getObjectId(), 'versionId' => (int)$fresh->getVersionId(),
					'externalId' => $linkId, 'attachedId' => (int)$entry->attachment?->getId(), 'userId' => $fresh->getUserId(),
				];
				if ($entry->isUnifiedObjectView())
				{
					$confirmation = Open\EntryAdmission::unifiedViewConfirmation(
						$entry->file, $entry->attachment, $entry->version, $fresh->getUserId(),
					);
					if ($confirmation === null)
					{
						return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
					}
					$context['confirmationFingerprints'] = $confirmation;
				}
				if ($linkId)
				{
					$revision = AccessRevocation::sourceRevisions([$linkId], true)[$linkId] ?? null;
					if ($revision === null)
					{
						return $this->failure('Unknown viewing source revision.', self::ERROR_CODE_BUSY);
					}
					if ($revision > 0)
					{
						$context['confirmationFingerprints']['sourceRevision'] = AccessRevocation::sourceRevisionFingerprint($revision);
					}
				}
				$json = \Bitrix\Main\Web\Json::encode($context);
				$identity = [
					'PLATFORM_USER_ID' => SharedSessionScope::viewSubject($fresh),
					'ACTOR_USER_ID' => null, 'ACCESS_SOURCE_TYPE' => $type,
					'ACCESS_SOURCE_ID' => $linkId ?: $context['attachedId'],
					'ACCESS_CONTEXT_HASH' => hash('sha256', $json), 'ACCESS_CONTEXT' => $json,
					'ACCESS_EXPIRES_AT' => $entry->link?->getDeathTime(),
				];
				$reserved = $this->reserveNewOpen($fresh, $key, $vo, null, null, null,
					sessionRowLocked: true, identity: $identity);
				if (!$reserved->isSuccess())
				{
					return $reserved;
				}
				$token = $reserved->getData()['openToken'];
				$fresh = $this->fetchLockedSession((int)$fresh->getId());
				$vo = DocumentSessionManager::extractVoMetadata($fresh);
			}
			$row = $this->fetchLocked(PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
				->where('OPEN_TOKEN', $token));
			if (!$row || !$this->canUseViewBinding($fresh, $row, $entry))
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			}
			return $this->snapshotOpenBody($fresh, $row, $vo, $body);
		}, lockObject: true);
	}

	public function allowsViewConfig(DocumentSession $session, string $token, Open\EntryAdmission $entry): bool
	{
		$fresh = DocumentSession::loadById((int)$session->getId());
		$row = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())->where('OPEN_TOKEN', $token)->fetch();
		return $row && $fresh && $this->canUseViewBinding($fresh, $row, $entry);
	}

	private function canUseViewBinding(DocumentSession $session, array $row, ?Open\EntryAdmission $entry): bool
	{
		return $entry !== null && SharedSessionScope::matchesViewBinding($session, $row)
			&& (int)$row['ACCESS_REVOKE_STATE'] === 0
			&& in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true)
			&& $row['ACCESS_EXPIRES_AT']?->getTimestamp() === $entry->link?->getDeathTime()?->getTimestamp()
			&& (!$row['ACCESS_EXPIRES_AT'] || $row['ACCESS_EXPIRES_AT']->getTimestamp() > time())
			&& $entry->matches($session)
			&& Open\EntryAdmission::canRetainView($session, $row);
	}

	public function prepareSharedOpen(DocumentSession $session, array $body): Result
	{
		if (!$session->isEdit() || ($body['grant']['mode'] ?? null) !== 'edit')
		{
			return $this->failure('Invalid editing grant.', 'vibeoffice_access_denied');
		}
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->failure('An opening requires its own transaction.', self::ERROR_CODE_BUSY);
		}
		$key = HostDocumentKey::resolve($session);
		$result = $this->stateRepository->withLockedDocument($key, function (array $state, ?File $lockedFile) use ($session, $body): Result {
			$fresh = $this->fetchLockedSession((int)$session->getId());
			if (SharedSessionScope::version($state) !== 1 || !$fresh
				|| $fresh->getExternalHash() !== $session->getExternalHash())
			{
				return $this->failure('Invalid shared opening binding.');
			}
			$vo = DocumentSessionManager::extractVoMetadata($fresh);
			$token = OpenAttemptState::readLastToken($vo);
			$row = $token ? $this->fetchLocked(PlatformSessionTable::query()
				->setSelect(SharedEditingSchema::sessionFields())->where('OPEN_TOKEN', $token)) : null;
			if (!$row || !SharedSessionScope::matchesBinding($fresh, $row))
			{
				return $this->failure('Invalid shared opening attempt.');
			}
			$checked = $this->checkSharedAccessLocked($row, $state, $lockedFile, opening: true);
			if (!$checked->isSuccess() || !($checked->getData()['allowed'] ?? false))
			{
				return $checked;
			}
			return $this->snapshotOpenBody($fresh, $row, $vo, $body);
		});

		return $this->publicSharedResult($result);
	}

	private function snapshotOpenBody(DocumentSession $fresh, array $row, array $vo, array $body): Result
	{
		$token = $row['OPEN_TOKEN'];
		$origins = $vo[DocumentSessionManager::CONTEXT_VO_CLIENT_ORIGINS_KEY] ?? [];
		if (!is_array($origins) || !array_key_exists($token, $origins))
		{
			return $this->unresolved('Missing opening origin.');
		}
		$body['user']['id'] = $row['PLATFORM_USER_ID'];
		$body['host_open_id'] = $token;
		unset($body['grant']['expires_at'], $body['client']);
		if ($row['ACCESS_EXPIRES_AT'] instanceof DateTime)
		{
			$body['grant']['expires_at'] = gmdate('Y-m-d\TH:i:s\Z', $row['ACCESS_EXPIRES_AT']->getTimestamp());
		}
		if (is_string($origins[$token]))
		{
			$body['client']['origin'] = $origins[$token];
		}
		$bodies = $vo[SharedOpenRequest::CONTEXT_KEY] ?? [];
		if (!is_array($bodies) || count($bodies) > SharedOpenRequest::MAX_ATTEMPTS)
		{
			return $this->unresolved('Invalid opening request snapshots.');
		}
		$needsSourceAuthorization = false;
		if (array_key_exists($token, $bodies))
		{
			$saved = $bodies[$token];
			$version = is_array($saved) ? ($saved['version'] ?? null) : null;
			if (!in_array($version, $fresh->isView() ? [1, 2] : [1], true) || !is_array($saved['body'] ?? null)
				|| !SharedOpenRequest::isValid($saved['body'])
				|| $saved['body']['host_open_id'] !== $token
				|| $saved['body']['user']['id'] !== $body['user']['id']
				|| ($saved['body']['grant'] ?? null) !== $body['grant']
				|| ($saved['body']['ended_editor_key'] ?? null) !== ($body['ended_editor_key'] ?? null)
				|| ($saved['body']['document']['permissions'] ?? null) !== $body['document']['permissions'])
			{
				return $this->unresolved('The opening request cannot be replayed.');
			}
			$body = $saved['body'];
			$needsSourceAuthorization = $version === 2;
		}
		else
		{
			$attempt = $this->readAttemptState($vo, $token);
			if (!is_array($attempt) || $attempt['fingerprint'] !== null
				|| count($bodies) >= SharedOpenRequest::MAX_ATTEMPTS || !SharedOpenRequest::isValid($body))
			{
				return $this->unresolved('The opening request cannot be recorded.');
			}
			$snapshot = $fresh->isView() ? SharedOpenRequest::maskSourceAuthorization($body) : $body;
			if ($snapshot === null)
			{
				return $this->unresolved('Could not record the opening source identity.');
			}
			$bodies[$token] = ['version' => $fresh->isView() ? 2 : 1, 'body' => $snapshot];
			if (!(new DocumentSessionManager())->mergeVoMetadataLocked($fresh,
				static function (array $current) use ($bodies): array {
					$current[SharedOpenRequest::CONTEXT_KEY] = $bodies;

					return $current;
				}))
			{
				return $this->unresolved('Could not persist the opening request.');
			}
		}

		return (new Result())->setData(['allowed' => true, 'openToken' => $token,
			'clientOrigin' => $origins[$token], 'body' => $body, 'needsSourceAuthorization' => $needsSourceAuthorization]);
	}

	public function validateSharedConfig(string $openToken, bool $retiringOriginal = false): Result
	{
		// A public denial must never cause an enclosing transaction to undo the recorded revoke.
		if (DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock())
		{
			return $this->failure('Config validation requires its own transaction.', self::ERROR_CODE_BUSY);
		}
		$result = $this->withOpenToken($openToken, function (array $row, array $state, ?File $lockedFile) use ($retiringOriginal): Result {
			return $state && SharedSessionScope::version($state) === 1
				? $this->checkSharedAccessLocked($row, $state, $lockedFile, $retiringOriginal)
				: $this->failure('Invalid shared configuration.');
		});

		return $this->publicSharedResult($result);
	}

	private function publicSharedResult(Result $result): Result
	{
		return $result->isSuccess() && ($result->getData()['allowed'] ?? true) === false
			? $this->failure('The editing source is unavailable.', 'vibeoffice_access_denied') : $result;
	}

	/** A successful denied outcome commits its pending revoke; callers expose errors after commit. */
	private function checkSharedAccessLocked(
		array $row, array $state, ?File $file, bool $retiringOriginal = false, bool $opening = false,
	): Result
	{
		$denied = (new Result())->setData(['allowed' => false]);
		$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
		if ($session?->isView())
		{
			return (new Result())->setData([
				'allowed' => $this->canUseViewBinding($session, $row, $this->viewEntry?->refresh()),
			]);
		}
		$access = SharedSessionScope::access($row);
		$checker = new SharedEditingAccess();
		if (!$session || !$access || !SharedSessionScope::matchesBinding($session, $row)
			|| !$checker->isCurrentVisitor($access))
		{
			return $denied;
		}
		$verified = $file ? $checker->revalidate($file, $access) : null;
		$fresh = $verified?->getData() ?? [];
		if ((int)$row['ACCESS_REVOKE_STATE'] !== 0 || !$session->isActive())
		{
			return $denied;
		}
		$readmit = $opening && $this->viewEntry !== null && $row['STATUS'] === PlatformSessionTable::STATUS_REFUSED
			&& $row['API_SESSION_ID'] === null && $row['EDITOR_KEY'] === null && $row['REV'] === null
			&& $this->isPristineReservation($session, $row) && $this->viewEntry->matchesEditingEntry($session, $row);
		if (!$readmit && !in_array($row['STATUS'], [PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_ACTIVE], true))
		{
			return $denied;
		}
		$expiry = $access['expiresAt']?->getTimestamp();
		$freshExpiry = ($fresh['expiresAt'] ?? null)?->getTimestamp();
		// A signed original-retirement retry can validate its old internal carrier.
		$retired = $retiringOriginal && (int)$state['EDIT_FENCE_STATE'] === 2
			&& $access['sourceType'] === 'internal' && !$session->isVersion() && !$session->getContext()?->getAttachedObjectId()
			&& $file && !$file->isLink() && (int)$file->getId() === (int)$state['OBJECT_ID']
			&& $this->stateRepository->isInCurrentNamespace($state);
		if (!$file || $file->isDeleted() || !$verified?->isSuccess()
			|| ($fresh['contextHash'] ?? null) !== $access['contextHash']
			|| ($freshExpiry !== null && ($expiry === null || $freshExpiry < $expiry))
			|| (!$retired
				&& !($readmit && $this->stateRepository->matchesRetiredEditingSource($state, $session, $file))
				&& ((int)$state['CONFLICTED'] !== 0 || !$this->stateRepository->isCurrentGeneration($session, $file))))
		{
			if ($readmit)
			{
				return $denied;
			}
			$updated = PlatformSessionTable::update($row['ID'], [
				'ACCESS_REVOKE_STATE' => 1, 'REVOKE_RETRY_AT' => new DateTime(), 'UPDATE_TIME' => new DateTime(),
			] + $this->requestedTimeFields($row));

			return $updated->isSuccess() ? $denied : (new Result())->addErrors($updated->getErrors());
		}

		if ($readmit)
		{
			// The token stays fenced. Its signed stage may request a fresh admission on the next poll.
			return $this->failure('A fresh editing admission is required.', self::ERROR_CODE_BUSY, ['readmitOpenId' => $row['OPEN_TOKEN']]);
		}

		return (new Result())->setData(['allowed' => true]);
	}

	/**
	 * Admits one send of the token. $sourcelessFingerprint is the digest of the same request without
	 * document.source_version, as sends were built before the field appeared: a send whose token is
	 * bound to that digest is admitted under it, and the result carries sourceVersionDropped so the
	 * caller sends the request without the field. $legacyFingerprint and $legacySourcelessFingerprint
	 * are the same two digests with the capabilities announced before main-state-open-v1: a token bound
	 * to one of them keeps that binding, only the header of the send is the current one.
	 */
	public function admitOpenSend(
		string $openToken,
		string $fingerprint,
		?array $replayBody = null,
		?string $sourcelessFingerprint = null,
		?string $legacyFingerprint = null,
		?string $legacySourcelessFingerprint = null,
	): Result
	{
		foreach ([$fingerprint, $sourcelessFingerprint, $legacyFingerprint, $legacySourcelessFingerprint] as $digest)
		{
			if ($digest !== null && preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1)
			{
				return $this->unresolved('Invalid Vibeoffice open fingerprint.');
			}
		}

		$outerTransaction = DocumentStateRepository::hasOpenTransaction() || DocumentStateRepository::holdsAnyLock();
		$result = $this->withOpenToken($openToken, function (array $row, array $document, ?File $lockedFile) use (
			$openToken, $fingerprint, $replayBody, $outerTransaction, $sourcelessFingerprint, $legacyFingerprint,
			$legacySourcelessFingerprint,
		): Result {
			if ($document && (int)$document['SESSION_TYPE'] === DocumentSession::TYPE_EDIT
				&& (int)$document['VERSION_ID'] === 0
				&& (int)($document['EDIT_SCOPE_VERSION'] ?? 0) === 0
				&& $this->stateRepository->hasSharedEditMarker((int)$document['OBJECT_ID']))
			{
				return $this->failure('The legacy editing room is closed.', self::ERROR_CODE_BUSY);
			}
			$shared = $document && SharedSessionScope::version($document) === 1;
			if ($document && !in_array(SharedSessionScope::version($document), [0, 1], true))
			{
				return $this->failure('Unknown editing scope version.');
			}
			if ($shared)
			{
				if ($outerTransaction)
				{
					return $this->failure('Send admission requires its own transaction.', self::ERROR_CODE_BUSY);
				}
				$checked = $this->checkSharedAccessLocked($row, $document, $lockedFile, opening: true);
				if (!$checked->isSuccess() || !$checked->getData()['allowed'])
				{
					return $checked;
				}
			}
			$status = $row['STATUS'];
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			if (!$session || !$session->isActive())
			{
				return $this->attemptRefusal(
					'Vibeoffice session is no longer active.',
					self::ERROR_CODE_FAILED,
					'session_inactive',
					$status,
				);
			}
			$sessionVo = DocumentSessionManager::extractVoMetadata($session);
			if (!$shared && isset($sessionVo['viewKey'])
				&& !$this->canUseViewBinding($session, $row, $this->viewEntry?->refresh()))
			{
				return $this->failure('The viewing source is unavailable.', 'vibeoffice_access_denied');
			}
			$seal = $this->sealedOpenRefusal($sessionVo, $openToken);
			if ($seal !== null)
			{
				return $seal;
			}
			$addressedCloseReplay = !$shared && $this->isAddressedOpenClosure($sessionVo, $row);
			$bound = $addressedCloseReplay
				|| ($status === PlatformSessionTable::STATUS_ACTIVE && $row['API_SESSION_ID'] !== null);
			if ($status !== PlatformSessionTable::STATUS_PENDING && !$bound)
			{
				return $this->attemptRefusal(
					'Vibeoffice open attempt is no longer pending.',
					self::ERROR_CODE_OPEN_UNRESOLVED,
					'attempt_not_openable',
					$status,
				);
			}
			if (
				!$row['CREATE_TIME'] instanceof DateTime
				|| time() - $row['CREATE_TIME']->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS
			)
			{
				return $this->expiredAttemptRefusal($row, $status);
			}
			$state = $this->readAttemptState($sessionVo, $openToken);
			if ($state === false || ($state === null && !OpenAttemptState::isLegacyRow($sessionVo, (int)$row['ID'])))
			{
				return $this->attemptRefusal(
					'Vibeoffice open attempt state is unknown.',
					self::ERROR_CODE_OPEN_UNRESOLVED,
					'attempt_state_unknown',
					$status,
				);
			}
			$firstSend = $status === PlatformSessionTable::STATUS_PENDING
				&& is_array($state)
				&& !$state['stop']
				&& $state['fingerprint'] === null
				&& $state['outstanding'] === 0
			;
			if ($firstSend)
			{
				$generation = $this->validateOpenGeneration($session);
				if (!$generation->isSuccess())
				{
					return $generation;
				}
			}
			// A bound token is replayed only as the latest attempt of its session, and only once its first
			// send bound the fingerprint: anything else would be a send no reservation stands for.
			if ($bound && (
				!is_array($state)
				|| $state['fingerprint'] === null
				|| $state['finalized']
				|| !OpenAttemptState::isLatestToken($sessionVo, $openToken)
			))
			{
				return $this->attemptRefusal(
					'Vibeoffice open attempt is no longer pending.',
					self::ERROR_CODE_OPEN_UNRESOLVED,
					'attempt_not_openable',
					$status,
					$state,
				);
			}
			$right = new OpenSendRight(
				$openToken,
				(string)$row['HOST_DOC_KEY'],
				(int)$session->getId(),
				$state !== null,
			);
			if ($state === null)
			{
				$invalidated = $shared && $session->isView() ? new Result()
				: $this->stateRepository->invalidateTerminalProof((string)$row['HOST_DOC_KEY']);

				return $invalidated->isSuccess() ? (new Result())->setData(['right' => $right]) : $invalidated;
			}

			$refusal = null;
			$transitionFailure = null;
			$sourceVersionDropped = false;
			$admitted = (new DocumentSessionManager())->persistOpenAttemptTransition(
				$session,
				function (array $vo) use (
					$openToken, $fingerprint, $bound, $status, $shared, $replayBody, $sourcelessFingerprint,
					$legacyFingerprint, $legacySourcelessFingerprint, &$refusal, &$sourceVersionDropped,
				): ?array {
					$state = $this->readAttemptState($vo, $openToken);
					if (!is_array($state))
					{
						$refusal = $this->attemptRefusal(
							'Vibeoffice open attempt state is unknown.',
							self::ERROR_CODE_OPEN_UNRESOLVED,
							'attempt_state_unknown',
							$status,
						);

						return null;
					}
					if ($state['stop'] || $state['outstanding'] >= OpenAttemptState::MAX_OUTSTANDING)
					{
						$refusal = $this->attemptRefusal(
							'Vibeoffice open attempt admits no more sends.',
							self::ERROR_CODE_OPEN_UNRESOLVED,
							$state['stop'] ? 'attempt_stopped' : 'outstanding_limit_reached',
							$status,
							$state,
						);

						return null;
					}
					// A pending attempt without debt owes no send, so a changed request may follow it under the
					// same token and origin snapshot; while a send is outstanding the first fingerprint binds.
					$sourceVersionDropped = false;
					$binds = $state['fingerprint'] !== null && ($shared || $bound || $state['outstanding'] > 0);
					if ($binds && !hash_equals($state['fingerprint'], $fingerprint))
					{
						// The first send went out before document.source_version (repeat it without the field)
						// or before main-state-open-v1 was announced (keep the binding of that send).
						foreach ([
							[$sourcelessFingerprint, true],
							[$legacyFingerprint, false],
							[$legacySourcelessFingerprint, true],
						] as [$earlier, $sourceless])
						{
							if ($earlier !== null && hash_equals($state['fingerprint'], $earlier))
							{
								$fingerprint = $earlier;
								$sourceVersionDropped = $sourceless;
								break;
							}
						}
					}
					if ($binds && !hash_equals($state['fingerprint'], $fingerprint))
					{
						$refusal = $this->attemptRefusal(
							'Vibeoffice open request differs from the first send of its token.',
							self::ERROR_CODE_OPEN_UNRESOLVED,
							'fingerprint_mismatch',
							$status,
							$state,
							fingerprintMatches: false,
						);

						return null;
					}
					if (!$shared && !$bound && $state['outstanding'] === 0 && $replayBody !== null)
					{
						$vo[self::OPEN_REPLAY_BODY] = ['token' => $openToken, 'body' => $replayBody];
					}
					$state['fingerprint'] = $fingerprint;
					$state['outstanding']++;
					$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY][$openToken] = $state;

					return $vo;
				},
				$transitionFailure,
				sessionRowLocked: $firstSend,
			);
			if (!$admitted)
			{
				return $refusal ?? $this->attemptRefusal(
					'Could not admit Vibeoffice open send.',
					self::ERROR_CODE_BUSY,
					$transitionFailure ?? 'registry_transition_failed',
					$status,
				);
			}

			$invalidated = $shared && $session->isView() ? new Result()
				: $this->stateRepository->invalidateTerminalProof((string)$row['HOST_DOC_KEY']);

			return $invalidated->isSuccess()
				? (new Result())->setData(['right' => $right, 'sourceVersionDropped' => $sourceVersionDropped])
				: $invalidated;
		});

		return $this->publicSharedResult($result);
	}

	/**
	 * The once-finalizer of an admitted send. The right is consumed before the first DB access, so a
	 * failed or unknown commit is never repeated: the debt then stays for good.
	 *
	 * A trusted completed transport of this very send, or a proof that it never left the host, writes off
	 * its own debt; a trusted allow pair also stops the attempt. Once stopped with no debt left, the attempt
	 * is finalized in the same transaction: its pending row is dropped, and a closed attempt issues the
	 * single owner of its reopen.
	 *
	 * The data carries configAllowed (the attempt was not stopped before this answer), finalized, candidate,
	 * owner and sessionIds of the finalization.
	 *
	 * A success over an untrusted transport keeps the opening compatible: it writes off the debt of its own
	 * send unless the attempt is stopped, so it never stops, finalizes or grants a reopen.
	 *
	 * @param string|null $candidate {@see OpenAttemptState::CANDIDATE_CLOSED} or CANDIDATE_EXPIRED of a
	 *        trusted allow pair, null otherwise
	 */
	public function settleOpenSend(
		OpenSendRight $right,
		bool $writeOff,
		?string $candidate = null,
		bool $untrustedSuccess = false,
		bool $finalizeLegacyTerminal = false,
	): Result
	{
		if (!$right->consume())
		{
			return $this->failure('Vibeoffice open send was already settled.');
		}
		$settled = [
			'configAllowed' => true,
			'legacyTerminal' => false,
			'finalized' => false,
			'candidate' => OpenAttemptState::CANDIDATE_NONE,
			'owner' => null,
			'sessionIds' => [],
		];
		if ($candidate !== null && $candidate !== OpenAttemptState::CANDIDATE_CLOSED
			&& $candidate !== OpenAttemptState::CANDIDATE_EXPIRED)
		{
			return $this->failure('Invalid Vibeoffice open outcome.');
		}

		return $this->stateRepository->withLockedDocument(
			$right->getHostDocKey(),
			function (array $document) use (
				$right, $writeOff, $candidate, $untrustedSuccess, $finalizeLegacyTerminal, $settled,
			): Result {
				$session = $this->fetchLockedSession($right->getDocumentSessionId());
				if (!$session)
				{
					return $this->unresolved('Vibeoffice open attempt carrier is missing.');
				}
				$token = $right->getOpenToken();
				$seal = $this->sealedOpenRefusal(DocumentSessionManager::extractVoMetadata($session), $token);
				if ($seal !== null)
				{
					return $seal;
				}
				if (!$right->isAccounted())
				{
					return (new Result())->setData($settled);
				}
				$binding = SharedSessionScope::version($document) === 1
					? $this->fetchLocked(PlatformSessionTable::query()
						->setSelect(['ID', 'ACCESS_REVOKE_STATE'])->where('OPEN_TOKEN', $right->getOpenToken()))
					: null;
				$revoked = $binding && (int)$binding['ACCESS_REVOKE_STATE'] !== 0;
				$transition = null;
				$recovering = false;
				$hasLegacyTerminal = false;
				$applied = (new DocumentSessionManager())->persistOpenAttemptTransition(
					$session,
					function (array $vo) use (
						$token, $writeOff, $candidate, $untrustedSuccess, $finalizeLegacyTerminal, $revoked,
						&$transition, &$recovering, &$hasLegacyTerminal,
					): ?array {
						$state = $this->readAttemptState($vo, $token);
						if (!is_array($state))
						{
							return null;
						}
						$before = $state;
						$recovery = $vo['openRecovery'][$token] ?? null;
						$hasLegacyTerminal = ($vo['legacyTerminalTokens'][$token] ?? false) === true
							|| (is_array($recovery) && ($recovery['legacyTerminal'] ?? false) === true);
						$canFinalizeLegacyRecovery = $finalizeLegacyTerminal && $hasLegacyTerminal
							&& is_array($recovery)
							&& in_array($recovery['status'] ?? null, ['reserved', 'admitted'], true);
						$recovering = $recovery !== null && !$canFinalizeLegacyRecovery
							&& (!is_array($recovery)
								|| !in_array($recovery['status'] ?? null, ['reserved', 'admitted'], true)
								|| ($recovery['legacyTerminal'] ?? false) === true);
						if ($recovering || $hasLegacyTerminal)
						{
							$state['stop'] = true;
						}
						$writeOff = $writeOff || ($untrustedSuccess && $candidate === null && !$state['stop']);
						if ($writeOff && $state['outstanding'] > 0)
						{
							$state['outstanding']--;
						}
						if ($candidate !== null && !$state['finalized'])
						{
							$state['stop'] = true;
							$state['candidate'] = OpenAttemptState::raiseCandidate($state['candidate'], $candidate);
						}
						if ($state['stop'] && $state['outstanding'] === 0 && !$state['finalized'])
						{
							$state['finalized'] = true;
							if (!$revoked
								&& !$recovering
								&& $state['candidate'] === OpenAttemptState::CANDIDATE_CLOSED
								&& !$hasLegacyTerminal)
							{
								$state['owner'] = bin2hex(random_bytes(16));
							}
						}
						if (!$recovering && $hasLegacyTerminal && $state['stop'] && $state['outstanding'] === 0)
						{
							$state['finalized'] = true;
							$state['owner'] = null;
							if (is_array($recovery))
							{
								$vo['openRecovery'][$token]['legacyTerminal'] = true;
								$vo['openRecovery'][$token]['status'] = 'closed';
							}
						}
						$transition = [$before, $state];
						$vo[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY][$token] = $state;

						return $vo;
					},
				);
				if (!$applied || $transition === null)
				{
					return $this->unresolved('Vibeoffice open attempt state could not be settled.');
				}
				[$before, $after] = $transition;
				$settled['revoked'] = $revoked;
				$settled['legacyTerminal'] = $hasLegacyTerminal && !$recovering && $after['finalized'];
				$settled['configAllowed'] = !$revoked && !$before['stop'] && !$recovering && !$hasLegacyTerminal;
				if ($revoked && (int)$binding['ACCESS_REVOKE_STATE'] === 1)
				{
					$retry = PlatformSessionTable::update($binding['ID'], ['REVOKE_RETRY_AT' => new DateTime()]);
					if (!$retry->isSuccess())
					{
						return (new Result())->addErrors($retry->getErrors());
					}
				}
				$settled['candidate'] = $after['candidate'];
				if ($candidate !== null && $after['candidate'] === $candidate && !$after['consumed'])
				{
					$row = $this->fetchLocked(PlatformSessionTable::query()
						->setSelect(['STATUS', 'OPEN_TOKEN', 'API_SESSION_ID'])->where('OPEN_TOKEN', $token));
					$vo = DocumentSessionManager::extractVoMetadata($session);
					$addressed = $row && $this->isAddressedOpenClosure($vo, $row);
					$settled['addressedCloseConfirmed'] = $addressed && $candidate === OpenAttemptState::CANDIDATE_CLOSED;
					$settled['addressedCloseExpired'] = $addressed && $candidate === OpenAttemptState::CANDIDATE_EXPIRED;
				}
				if ($recovering || $before['finalized'] || !$after['finalized'])
				{
					return (new Result())->setData($settled);
				}

				$settled['finalized'] = true;
				$settled['owner'] = $after['owner'];
				$pending = $this->fetchLocked(PlatformSessionTable::query()
					->setSelect(array_values(array_intersect(['ID', 'STATUS', 'ACCESS_REVOKE_STATE'],
						SharedEditingSchema::sessionFields())))
					->where('OPEN_TOKEN', $token));
				if ($pending && $pending['STATUS'] === PlatformSessionTable::STATUS_PENDING
					&& (int)($pending['ACCESS_REVOKE_STATE'] ?? 0) === 0)
				{
					$delete = PlatformSessionTable::delete($pending['ID']);
					if (!$delete->isSuccess())
					{
						return (new Result())->addErrors($delete->getErrors());
					}
				}
				$settled['sessionIds'] = $this->eligibleSessionIds([$right->getDocumentSessionId()]);

				return (new Result())->setData($settled);
			},
		);
	}

	/**
	 * The state of the token: an array for an attempt reserved with a state, null for a legacy attempt
	 * reserved before it, false when the state is missing or corrupt although it must exist.
	 */
	private function readAttemptState(array $vo, string $token): array|false|null
	{
		$map = OpenAttemptState::readMap($vo);
		if ($map === null)
		{
			return false;
		}
		if (!array_key_exists($token, $map))
		{
			return OpenAttemptState::readLastToken($vo) === $token ? false : null;
		}

		return OpenAttemptState::isValid($map[$token]) ? $map[$token] : false;
	}

	private function fetchLockedSession(int $sessionId): ?DocumentSession
	{
		$row = $this->fetchLocked(DocumentSessionTable::query()->setSelect(['*'])->where('ID', $sessionId));

		return $row ? DocumentSession::buildFromArray($row) : null;
	}

	private function getClientOriginProvider(): ClientOriginProviderInterface
	{
		return $this->clientOriginProvider ??= new ConfiguredClientOriginProvider(
			ServiceLocator::getInstance()->get('disk.vibeofficeConfiguration'),
		);
	}

	/** Returns terminal=true and eligible sessionIds when a close won the race with open. */
	public function completeOpen(string $openToken, array $metadata, bool $trustedTransport = false): Result
	{
		return $this->completeOpenMetadata($openToken, $metadata, false, $trustedTransport);
	}

	public function completeRecoveredOpen(string $openToken, array $metadata): Result
	{
		return $this->completeOpenMetadata($openToken, $metadata, true);
	}

	private function completeOpenMetadata(
		string $openToken,
		array $metadata,
		bool $recovered,
		bool $trustedTransport = false,
	): Result
	{
		$uuid = $this->normalizeUuid($metadata['session_id'] ?? null);
		$editorKey = $metadata['editor_key'] ?? null;
		$rev = $metadata['rev'] ?? null;
		if (!$uuid || !$this->isEditorKey($editorKey) || !$this->isRevision($rev))
		{
			return $this->failure('Invalid Vibeoffice open metadata.');
		}

		$joined = $metadata['joined'] ?? null;

		return $this->withOpenToken(
			$openToken,
			function (array $pending, array $document, ?File $lockedFile) use (
				$uuid, $editorKey, $rev, $recovered, $joined, $trustedTransport,
			): Result {
			$hostDocKey = $pending['HOST_DOC_KEY'];
			$sessionId = (int)$pending['DOCUMENT_SESSION_ID'];
			$shared = $document && SharedSessionScope::version($document) === 1;
			$revoked = $shared && (int)$pending['ACCESS_REVOKE_STATE'] !== 0;
			if (!in_array($pending['STATUS'], [
				PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_REFUSED,
			], true) && !($revoked && $pending['API_SESSION_ID'] === null))
			{
				if ($pending['API_SESSION_ID'] !== $uuid)
				{
					return $this->failure('Vibeoffice open was already completed with another UUID.');
				}

				return $this->completionResult($pending, $sessionId);
			}

			$query = DocumentSessionTable::query()->setSelect(['*'])->where('ID', $sessionId);
			$sessionRow = $this->fetchLocked($query);
			$session = $sessionRow ? DocumentSession::buildFromArray($sessionRow) : null;
			if ((!$session || !$session->isActive()) && !$revoked)
			{
				return $this->failure('Vibeoffice session is no longer active.');
			}

			$known = $this->findUuid($uuid);
			if ($known && (
				$known['HOST_DOC_KEY'] !== $hostDocKey
				|| ((int)$known['DOCUMENT_SESSION_ID'] > 0 && (int)$known['DOCUMENT_SESSION_ID'] !== $sessionId)
				|| ($known['OPEN_TOKEN'] !== null && $known['SHORT_LINK_ID'] !== $pending['SHORT_LINK_ID'])
			))
			{
				return $this->failure('Vibeoffice UUID is already bound to another session.');
			}

			$identity = [];
			if ($shared)
			{
				$access = SharedSessionScope::access($pending);
				if (($session && !SharedSessionScope::matchesGrantBinding($session, $pending))
					|| !$access || ($access['context']['objectId'] ?? null) !== (int)$document['OBJECT_ID'])
				{
					return $this->failure('Invalid shared completion binding.');
				}
				foreach (['PLATFORM_USER_ID', 'ACTOR_USER_ID', 'ACCESS_SOURCE_TYPE', 'ACCESS_SOURCE_ID',
					'ACCESS_CONTEXT_HASH', 'ACCESS_CONTEXT', 'ACCESS_EXPIRES_AT'] as $field)
				{
					$identity[$field] = $pending[$field];
					$knownValue = $known[$field] ?? null;
					$ownValue = $pending[$field];
					if ($knownValue instanceof DateTime)
					{
						$knownValue = $knownValue->getTimestamp();
					}
					if ($ownValue instanceof DateTime)
					{
						$ownValue = $ownValue->getTimestamp();
					}
					if ($knownValue !== null && $knownValue !== $ownValue)
					{
						return $this->failure('Vibeoffice UUID belongs to another access source.');
					}
				}
				if ($known && $known['OPEN_TOKEN'] !== null && $known['OPEN_TOKEN'] !== $pending['OPEN_TOKEN'])
				{
					return $this->failure('Vibeoffice UUID belongs to another opening.');
				}
				$ban = max((int)$pending['ACCESS_REVOKE_STATE'], (int)($known['ACCESS_REVOKE_STATE'] ?? 0));
				$attempt = $session
					? $this->readAttemptState(DocumentSessionManager::extractVoMetadata($session), $pending['OPEN_TOKEN'])
					: false;
				$identity['ACCESS_REVOKE_STATE'] = $ban === 2
					&& is_array($attempt) && $attempt['outstanding'] > 0 ? 1 : $ban;
				$identity['REVOKE_RETRY_AT'] = $identity['ACCESS_REVOKE_STATE'] === 1 ? new DateTime() : null;
				if (SharedEditingSchema::hasRevokeTelemetry())
				{
					$times = array_filter([$pending['REVOKE_REQUESTED_AT'] ?? null, $known['REVOKE_REQUESTED_AT'] ?? null],
						static fn($value): bool => $value instanceof DateTime);
					usort($times, static fn(DateTime $a, DateTime $b): int => $a->getTimestamp() <=> $b->getTimestamp());
					$identity['REVOKE_REQUESTED_AT'] = $times[0] ?? null;
				}
			}
			$terminal = ($shared && (int)$identity['ACCESS_REVOKE_STATE'] === 2)
				|| $pending['STATUS'] === PlatformSessionTable::STATUS_TERMINATED
				|| ($known && $known['STATUS'] === PlatformSessionTable::STATUS_TERMINATED)
				|| $this->isEditorGenerationTerminated($hostDocKey, $editorKey, $rev);
			$vo = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
			$token = $pending['OPEN_TOKEN'];
			if ($session && !$recovered && (($vo['legacyTerminalTokens'][$token] ?? false) === true
				|| ($vo['openRecovery'][$token]['legacyTerminal'] ?? false) === true))
			{
				$terminal = true;
			}
			$fields = $identity + [
				'API_SESSION_ID' => $uuid,
				'DOCUMENT_SESSION_ID' => $sessionId,
				'SHORT_LINK_ID' => $pending['SHORT_LINK_ID'],
				'OPEN_TOKEN' => $pending['OPEN_TOKEN'],
				'EDITOR_KEY' => $editorKey,
				'REV' => $rev,
				'STATUS' => $terminal ? PlatformSessionTable::STATUS_TERMINATED : PlatformSessionTable::STATUS_ACTIVE,
				'UPDATE_TIME' => new DateTime(),
			];
			if ($known)
			{
				$delete = PlatformSessionTable::delete($pending['ID']);
				if (!$delete->isSuccess())
				{
					return (new Result())->addErrors($delete->getErrors());
				}
			}
			$survivingRow = $known ?? $pending;
			$addressedTombstone = !$shared && $trustedTransport && $known
				&& $known['STATUS'] === PlatformSessionTable::STATUS_TERMINATED
				&& $known['DOCUMENT_SESSION_ID'] === null && $known['OPEN_TOKEN'] === null;
			if ($addressedTombstone)
			{
				$fields['CREATE_TIME'] = $pending['CREATE_TIME'];
			}
			$update = PlatformSessionTable::update($survivingRow['ID'], $fields);
			if (!$update->isSuccess())
			{
				return (new Result())->addErrors($update->getErrors());
			}

			$sessionMetadata = [
				'session_id' => $uuid,
				'editor_key' => $editorKey,
				'rev' => $rev,
			];
			$recoveredBaseline = $vo['openRecovery'][$pending['OPEN_TOKEN']]['contentVersion'] ?? null;
			foreach ($vo['openRecovery'] ?? [] as $origin)
			{
				if (is_array($origin) && ($origin['nextOpenToken'] ?? null) === $pending['OPEN_TOKEN']
					&& ($origin['sessionOutcome'] ?? null) === 'live')
				{
					if (!$recovered && !is_bool($joined))
					{
						return $this->unresolved('The successor open join outcome is unknown.');
					}
					$samePlacement = ($origin['editorKey'] ?? null) === $editorKey
						&& ($origin['rev'] ?? null) === $rev;
					if ($samePlacement && ($recovered || $joined))
					{
						$recovered = true;
						$recoveredBaseline = $origin['contentVersion'] ?? null;
					}
					break;
				}
			}
			if ($recovered && !$terminal && $session && $session->isEdit() && !$session->isVersion())
			{
				$baseline = $recoveredBaseline;
				if (!is_int($baseline) || $baseline < 0)
				{
					return $this->failure('The original content baseline is unknown.', 'saved_state_unknown');
				}
				$sessionMetadata[DocumentSessionManager::CONTEXT_VO_OPENED_CONTENT_VERSION_KEY] = $baseline;
			}
			elseif (!$terminal && $session && $session->isEdit() && !$session->isVersion())
			{
				// This primary transaction starts after open returns; its File model may predate that wait.
				$file = FileTable::query()->setSelect(['GLOBAL_CONTENT_VERSION'])
					->where('ID', (int)$session->getObjectId())->fetch();
				if (!$file || $file['GLOBAL_CONTENT_VERSION'] === null)
				{
					if (!$shared)
					{
						return $this->failure('The opened document is unavailable.');
					}
				}
				else
				{
					$sessionMetadata[DocumentSessionManager::CONTEXT_VO_OPENED_CONTENT_VERSION_KEY]
						= (int)$file['GLOBAL_CONTENT_VERSION'];
				}
			}
			if ($session && !(new DocumentSessionManager())->persistSessionMetadata($session, $sessionMetadata))
			{
				return $this->failure('Could not persist Vibeoffice open metadata.', self::ERROR_CODE_BUSY);
			}

			$completedRow = $fields + $survivingRow;
			if ($addressedTombstone && !$this->rememberAddressedOpenClosure($completedRow))
			{
				return $this->failure('Could not record addressed Vibeoffice close.', self::ERROR_CODE_BUSY);
			}
			$result = $this->completionResult($completedRow, $sessionId);
			if ($shared && !$terminal)
			{
				$checked = $this->checkSharedAccessLocked($completedRow, $document, $lockedFile);
				if (!$checked->isSuccess())
				{
					return $checked;
				}
				$result->setData(array_replace($result->getData(), ['configAllowed' => $checked->getData()['allowed']]));
			}

			return $result;
		});
	}

	public function refuseOpen(string $openToken): Result
	{
		try
		{
			return $this->withOpenToken($openToken, function (array $row): Result {
				$sessionId = (int)$row['DOCUMENT_SESSION_ID'];
				$sessionRow = $this->fetchLocked(DocumentSessionTable::query()
					->setSelect(['*'])->where('ID', $sessionId));
				$session = $sessionRow ? DocumentSession::buildFromArray($sessionRow) : null;
				if (!$session || HostDocumentKey::resolve($session) !== $row['HOST_DOC_KEY'])
				{
					return $this->failure('Invalid Vibeoffice open binding.');
				}

				$marked = $row['STATUS'] === PlatformSessionTable::STATUS_REFUSED
					&& ($row['API_SESSION_ID'] === null || $row['API_SESSION_ID'] === '');
				if ($row['STATUS'] === PlatformSessionTable::STATUS_PENDING
					&& ($row['API_SESSION_ID'] === null || $row['API_SESSION_ID'] === ''))
				{
					$state = $this->readAttemptState(
						DocumentSessionManager::extractVoMetadata($session), $row['OPEN_TOKEN'],
					);
					if (!is_array($state) || OpenAttemptState::hasDebt($state) || $state['stop'])
					{
						return $this->unresolved('Vibeoffice open attempt still has an unknown outcome.');
					}
					$update = $this->markOpenRefused($row);
					if (!$update->isSuccess())
					{
						return (new Result())->addErrors($update->getErrors());
					}
					$marked = true;
				}

				return (new Result())->setData([
					'marked' => $marked,
					'openToken' => $row['OPEN_TOKEN'],
					'documentSessionId' => $sessionId,
					'hostDocKey' => $row['HOST_DOC_KEY'],
				]);
			});
		}
		catch (\Throwable $exception)
		{
			return $this->failure($exception->getMessage());
		}
	}

	/** The final save is known and a copy is offered. Never cancel a reservation that admitted a send. */
	public function refuseUnsentOpensForCopy(array $document, DocumentSession $requester, OpeningBudget $budget): Result
	{
		$budget->requireTime();
		$key = $document['HOST_DOC_KEY'];
		if (!DocumentStateRepository::hasOpenTransaction() || !DocumentStateRepository::isDocumentLocked($key)
			|| !HostDocumentKey::matchesSharedEditScope($document, $key)
			|| (int)$document['OBJECT_ID'] !== (int)$requester->getObjectId()
			|| !$this->stateRepository->isInCurrentNamespace($document))
		{
			return $this->failure('The save recovery scope is unavailable.', self::ERROR_CODE_BUSY);
		}
		$requester = $this->fetchLockedSession((int)$requester->getId());
		$token = $requester ? OpenAttemptState::readLastToken(DocumentSessionManager::extractVoMetadata($requester)) : null;
		$refused = $token !== null ? $this->fetchLocked(PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', $key)->where('OPEN_TOKEN', $token)) : null;
		if (!$refused || !SharedSessionScope::matchesBinding($requester, $refused)
			|| $refused['STATUS'] !== PlatformSessionTable::STATUS_REFUSED || $refused['API_SESSION_ID'] !== null
			|| (int)$refused['ACCESS_REVOKE_STATE'] !== 0)
		{
			return new Result();
		}
		$source = SharedSessionScope::access($refused)['context']['confirmationFingerprints'] ?? [];
		foreach ($this->stateRepository->iteratePendingOpensForCopy($refused, $budget) as $row)
		{
			$carrier = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			if (!$carrier || !$carrier->isActive() || !SharedSessionScope::matchesBinding($carrier, $row)
				|| (SharedSessionScope::access($row)['context']['confirmationFingerprints'] ?? []) !== $source)
			{
				continue;
			}
			if (!$this->isPristineReservation($carrier, $row))
			{
				continue;
			}
			$budget->requireTime();
			// The send gate takes the same document lock and requires a pending row.
			$result = $this->markOpenRefused($row);
			if (!$result->isSuccess())
			{
				return $result;
			}
		}
		return new Result();
	}

	private function isPristineReservation(DocumentSession $session, array $row): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$floor = OpenAttemptState::readFloor($vo);

		return $floor !== null && (int)$row['ID'] >= $floor && !OpenAttemptState::hasUnfinishedRecovery($vo)
			&& OpenAttemptState::isUnsent($this->readAttemptState($vo, $row['OPEN_TOKEN']));
	}

	private function markOpenRefused(array $row): Result
	{
		return PlatformSessionTable::update($row['ID'], [
			'STATUS' => PlatformSessionTable::STATUS_REFUSED,
			'UPDATE_TIME' => new DateTime(),
		]);
	}

	/**
	 * A local cancel proves nothing about the request already sent with the token: the pending
	 * attempt, its token and snapshot stay, and no local session becomes eligible for finalization.
	 */
	public function cancelOpen(string $openToken): Result
	{
		if (!$this->normalizeUuid($openToken))
		{
			return $this->failure('Invalid Vibeoffice open token.');
		}

		return (new Result())->setData(['sessionIds' => []]);
	}

	/** Stop an abandoned shared admission; only a subsequent platform ACK can end its debt. */
	public function abandonSharedOpen(string $openToken): Result
	{
		return $this->withOpenToken($openToken, function (array $row, array $document): Result {
			if (SharedSessionScope::version($document) !== 1
				|| $row['STATUS'] !== PlatformSessionTable::STATUS_PENDING
				|| $row['API_SESSION_ID'] !== null)
			{
				return new Result();
			}
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			if (!$session || !SharedSessionScope::matchesBinding($session, $row))
			{
				return $this->unresolved('The abandoned editing admission is unknown.');
			}
			$result = $this->markRevokeLocked($row);
			return $result->isSuccess()
				? $result->setData($result->getData() + ['registryId' => (int)$row['ID']]) : $result;
		});
	}

	/**
	 * Drops the pending attempt. Only for a caller that holds a definitive answer of the platform
	 * on this very token and a known state without outstanding sends; any other outcome is retained.
	 */
	public function cancelDefinitiveOpen(
		string $openToken, bool $discardAttempt = false, ?Open\OpenReason $replacementRefusal = null,
	): Result
	{
		return $this->withOpenToken($openToken, function (array $row) use (
			$openToken, $discardAttempt, $replacementRefusal,
		): Result {
			if ($row['STATUS'] !== PlatformSessionTable::STATUS_PENDING
				|| (int)($row['ACCESS_REVOKE_STATE'] ?? 0) !== 0)
			{
				return (new Result())->setData(['sessionIds' => []]);
			}
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			$vo = $session ? DocumentSessionManager::extractVoMetadata($session) : [];
			$state = $session ? $this->readAttemptState($vo, $openToken) : null;
			if (!is_array($state) || OpenAttemptState::hasDebt($state)
				|| !empty($vo[OpenAttemptState::SEALED_TOKENS_KEY][$openToken]))
			{
				return $this->unresolved('Vibeoffice open attempt still has outstanding sends.');
			}
			$recovery = is_array($vo['openRecovery'] ?? null) ? ($vo['openRecovery'][$openToken] ?? null) : null;
			$hasLegacyTerminal = !empty($vo['legacyTerminalTokens'][$openToken])
				|| (is_array($recovery) && !empty($recovery['legacyTerminal']));
			$hasUnfinishedRecovery = array_key_exists('openRecovery', $vo)
				&& (!is_array($vo['openRecovery'])
					|| (array_key_exists($openToken, $vo['openRecovery'])
						&& OpenAttemptState::hasUnfinishedRecovery(['openRecovery' => [$openToken => $recovery]])));
			if ($discardAttempt && (
				$row['API_SESSION_ID'] !== null
				|| $state['fingerprint'] === null
				|| $state['outstanding'] !== 0
				|| $state['stop']
				|| $state['finalized']
				|| $state['candidate'] !== 'none'
				|| $state['owner'] !== null
				|| $state['consumed']
				|| $hasLegacyTerminal
				|| $hasUnfinishedRecovery
			))
			{
				return $this->unresolved('Vibeoffice open attempt is unresolved.');
			}

			$result = PlatformSessionTable::delete($row['ID']);
			if (!$result->isSuccess())
			{
				return (new Result())->addErrors($result->getErrors());
			}
			if ($discardAttempt)
			{
				$state['stop'] = true;
				$state['finalized'] = true;
				$vo['openAttempts'][$openToken] = $state;
				$this->discardUnsupportedOpenAttempt($vo, $openToken);
			}
			$recordRefusal = $replacementRefusal !== null && OpenAttemptState::readLastToken($vo) === $openToken;
			if ($recordRefusal)
			{
				$vo[DocumentSessionManager::CONTEXT_VO_REPLACEMENT_REFUSAL_KEY] = [
					$openToken => $replacementRefusal->value,
				];
			}
			if ($discardAttempt || $recordRefusal)
			{
				if (!(new DocumentSessionManager())->persistOpenAttemptTransition($session,
					static fn(array $metadata): array => $vo))
				{
					return $this->unresolved('The refused open reservation could not be removed.');
				}
			}

			return (new Result())->setData([
				'sessionIds' => $this->eligibleSessionIds([(int)$row['DOCUMENT_SESSION_ID']]),
			]);
		});
	}

	protected function discardUnsupportedOpenAttempt(array &$vo, string $token): void
	{
		foreach (['openRecovery', 'clientOrigins', 'legacyTerminalTokens'] as $key)
		{
			unset($vo[$key][$token]);
			if (is_array($vo[$key] ?? null) && $vo[$key] === [])
			{
				unset($vo[$key]);
			}
		}
	}

	private function hasConsumedOrLinkedPredecessor(array $vo, string $token): bool
	{
		foreach ($vo['openRecovery'] ?? [] as $recovery)
		{
			if (is_array($recovery) && ($recovery['nextOpenToken'] ?? null) === $token)
			{
				return true;
			}
		}
		foreach ($vo['openAttempts'] ?? [] as $otherToken => $state)
		{
			if ($otherToken !== $token && OpenAttemptState::isValid($state) && $state['consumed'])
			{
				return true;
			}
		}

		return false;
	}

	protected function removeOpenAttemptTokenFromContext(array &$vo, string $token): void
	{
		foreach (['openRecovery', 'openAttempts', 'clientOrigins', 'legacyTerminalTokens'] as $key)
		{
			unset($vo[$key][$token]);
			if (is_array($vo[$key] ?? null) && $vo[$key] === [])
			{
				unset($vo[$key]);
			}
		}
		if (($vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY] ?? null) === $token)
		{
			$remaining = is_array($vo['openAttempts'] ?? null) ? array_keys($vo['openAttempts']) : [];
			if ($remaining === [])
			{
				unset($vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY]);
			}
			else
			{
				$vo[DocumentSessionManager::CONTEXT_VO_LAST_OPEN_TOKEN_KEY] = (string)end($remaining);
			}
		}
		if (is_array($vo['participantOpenTokens'] ?? null))
		{
			foreach ($vo['participantOpenTokens'] as $participant => $mappedToken)
			{
				if ($mappedToken === $token)
				{
					unset($vo['participantOpenTokens'][$participant]);
				}
			}
			if ($vo['participantOpenTokens'] === [])
			{
				unset($vo['participantOpenTokens']);
			}
		}
	}

	/** Removes only reservations whose request was never admitted, under the document transaction. */
	public function cancelUnsentPendingOpens(int $documentSessionId): Result
	{
		$session = $this->fetchLockedSession($documentSessionId);
		if ($session === null)
		{
			return new Result();
		}
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$rows = $this->queryLocked(PlatformSessionTable::query()->setSelect(['ID', 'OPEN_TOKEN'])
			->where('DOCUMENT_SESSION_ID', $documentSessionId)->where('STATUS', PlatformSessionTable::STATUS_PENDING)
			->whereNull('API_SESSION_ID'));
		$changed = false;
		foreach ($rows as $row)
		{
			$token = (string)$row['OPEN_TOKEN'];
			$rawState = $vo['openAttempts'][$token] ?? null;
			if (!OpenAttemptState::isValid($rawState))
			{
				continue;
			}
			$recovery = $vo['openRecovery'][$token] ?? null;
			$recoveryStatus = is_array($recovery) ? ($recovery['status'] ?? null) : null;
			if ($rawState['fingerprint'] !== null || $rawState['outstanding'] !== 0
				|| $rawState['stop'] || $rawState['finalized']
				|| ($recovery !== null && !is_array($recovery))
				|| ($recoveryStatus !== null && $recoveryStatus !== 'reserved'))
			{
				continue;
			}
			$deleted = PlatformSessionTable::delete($row['ID']);
			if (!$deleted->isSuccess())
			{
				return (new Result())->addErrors($deleted->getErrors());
			}
			if ($this->hasConsumedOrLinkedPredecessor($vo, $token))
			{
				$rawState['stop'] = true;
				$rawState['finalized'] = true;
				$vo['openAttempts'][$token] = $rawState;
				$this->discardUnsupportedOpenAttempt($vo, $token);
			}
			else
			{
				$this->removeOpenAttemptTokenFromContext($vo, $token);
			}
			$changed = true;
		}
		if ($changed && !(new DocumentSessionManager())->persistOpenAttemptTransition($session,
			static fn(array $metadata): array => $vo))
		{
			return $this->unresolved('The unsent open reservation could not be removed.');
		}

		return new Result();
	}

	/** Historical pending rows deliberately retain an unknown origin. */
	private function requestedTimeFields(array $row): array
	{
		return (int)$row['ACCESS_REVOKE_STATE'] === 0 && SharedEditingSchema::hasRevokeTelemetry()
			? ['REVOKE_REQUESTED_AT' => $row['REVOKE_REQUESTED_AT'] ?? new DateTime()] : [];
	}

	/** Called by a source mutation after the real file and this binding have been locked. */
	public function markRevokeLocked(array $row): Result
	{
		if (!DocumentStateRepository::hasOpenTransaction())
		{
			return $this->failure('Revoke requires the source transaction.');
		}
		$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
		$attempt = $session && is_string($row['OPEN_TOKEN'])
			? $this->readAttemptState(DocumentSessionManager::extractVoMetadata($session), $row['OPEN_TOKEN'])
			: false;
		$confirmed = (int)$row['ACCESS_REVOKE_STATE'] === 2
			&& (!is_array($attempt) || $attempt['outstanding'] === 0);
		if (!$confirmed && (int)$row['ACCESS_REVOKE_STATE'] !== 1)
		{
			$updated = PlatformSessionTable::update($row['ID'], [
				'ACCESS_REVOKE_STATE' => 1, 'REVOKE_RETRY_AT' => new DateTime(), 'UPDATE_TIME' => new DateTime(),
			] + $this->requestedTimeFields($row));
			if (!$updated->isSuccess())
			{
				return (new Result())->addErrors($updated->getErrors());
			}
		}
		if ($session && SharedSessionScope::matchesGrantBinding($session, $row) && $session->isActive())
		{
			$updated = DocumentSessionTable::update($session->getId(), ['STATUS' => DocumentSession::STATUS_NON_ACTIVE]);
			if (!$updated->isSuccess())
			{
				return (new Result())->addErrors($updated->getErrors());
			}
		}

		return (new Result())->setData(['pending' => !$confirmed]);
	}

	/** Validates the platform acknowledgement before completing the local revoke. */
	public function confirmRevokeLocked(string $hostDocKey, string $subject, array $ack): Result
	{
		$placement = $ack['placement'] ?? null;
		if (($ack['confirmation_version'] ?? null) !== 1 || ($ack['host_doc_key'] ?? null) !== $hostDocKey
			|| ($ack['subject'] ?? null) !== $subject || ($ack['result'] ?? null) !== 'confirmed'
			|| !array_key_exists('placement', $ack) || preg_match('/^vp1_[a-f0-9]{32}$/D', $subject) !== 1
			|| ($placement !== null && (!is_array($placement)
				|| !$this->normalizeUuid($placement['instance_id'] ?? null)
				|| !is_string($placement['editor_key'] ?? null) || $placement['editor_key'] === ''
				|| !is_int($placement['rev'] ?? null) || $placement['rev'] < 0)))
		{
			return $this->failure('Invalid revoke acknowledgement.');
		}

		return $this->completeRevokeLocked($hostDocKey, $subject);
	}

	/**
	 * The caller must obtain a successful platform response to a revoke sent after all admitted sends settled.
	 * Completion ends local liveness and retains content evidence and identity carriers.
	 */
	public function completeRevokeLocked(string $hostDocKey, string $subject): Result
	{
		if (!DocumentStateRepository::isDocumentLocked($hostDocKey) || !DocumentStateRepository::hasOpenTransaction())
		{
			return $this->failure('Revoke completion requires the document transaction.');
		}
		if (preg_match('/^vp1_[a-f0-9]{32}$/D', $subject) !== 1)
		{
			return $this->failure('Invalid revoke subject.');
		}
		$document = $this->stateRepository->getByKey($hostDocKey);
		$isolated = $document && SharedSessionScope::version($document) === 0 && (int)$document['SESSION_TYPE'] === DocumentSession::TYPE_VIEW;
		if (!$document || (!$isolated && SharedSessionScope::version($document) !== 1))
		{
			return $this->failure('Unknown revoke scope.');
		}
		$rows = $this->queryLocked(PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', $hostDocKey)->where('PLATFORM_USER_ID', $subject));
		$confirmedCount = 0;
		foreach ($rows as $row)
		{
			$viewGrant = (SharedSessionScope::access($row)['context']['grantMode'] ?? null) === 'view';
			if ((int)$row['ACCESS_REVOKE_STATE'] !== 1 || !is_string($row['OPEN_TOKEN'])
				|| ($isolated && !$viewGrant))
			{
				continue;
			}
			$session = $this->fetchLockedSession((int)$row['DOCUMENT_SESSION_ID']);
			if (!$session && ($viewGrant || $row['STATUS'] === PlatformSessionTable::STATUS_PENDING))
			{
				continue;
			}
			if ($session)
			{
				if (!SharedSessionScope::matchesGrantBinding($session, $row))
				{
					continue;
				}
				$vo = DocumentSessionManager::extractVoMetadata($session);
				$attempt = $this->readAttemptState($vo, $row['OPEN_TOKEN']);
				if (!is_array($attempt) || $attempt['outstanding'] !== 0)
				{
					continue;
				}
				$token = $row['OPEN_TOKEN'];
				$persisted = (new DocumentSessionManager())->persistOpenAttemptTransition(
					$session,
					static function (array $current) use ($token): array {
						$attempt = &$current[DocumentSessionManager::CONTEXT_VO_OPEN_ATTEMPTS_KEY][$token];
						$attempt['stop'] = true;
						$attempt['finalized'] = true;
						$attempt['owner'] = null;
						$attempt['consumed'] = true;

						return $current;
					},
				);
				if (!$persisted)
				{
					return $this->failure('Could not finish the revoked open attempt.');
				}
			}
			$updated = PlatformSessionTable::update($row['ID'], [
				'ACCESS_REVOKE_STATE' => 2, 'STATUS' => PlatformSessionTable::STATUS_TERMINATED,
				'REVOKE_RETRY_AT' => null, 'UPDATE_TIME' => new DateTime(),
			]);
			if (!$updated->isSuccess())
			{
				return (new Result())->addErrors($updated->getErrors());
			}
			$confirmedCount++;
		}

		return (new Result())->setData(['confirmedCount' => $confirmedCount]);
	}

	/** Move only confirmed live bindings; pending responses retain their original generation fence. */
	public function advanceActivePlacement(string $hostDocKey, string $editorKey, int $rev): Result
	{
		if (!$this->isEditorKey($editorKey) || !$this->isRevision($rev))
		{
			return $this->failure('Invalid Vibeoffice editor generation.');
		}

		return $this->stateRepository->withLockedDocument($hostDocKey,
			fn(array $state): Result => $this->advanceActivePlacementLocked($state, $editorKey, $rev),
		);
	}

	/** The caller already owns the document, real file and state locks in its SQL transaction. */
	public function advanceActivePlacementLocked(array $state, string $editorKey, int $rev): Result
	{
		return $this->advancePlacementLocked($state, $editorKey, $rev, false);
	}

	/** A signed saved or no-change terminal can settle an admitted binding after its revoke ACK. */
	public function advanceTerminalPlacementLocked(array $state, string $editorKey, int $rev): Result
	{
		return $this->advancePlacementLocked($state, $editorKey, $rev, true);
	}

	private function advancePlacementLocked(array $state, string $editorKey, int $rev, bool $includeRevoked): Result
	{
		$hostDocKey = $state['HOST_DOC_KEY'] ?? null;
		if (!is_string($hostDocKey) || !DocumentStateRepository::isDocumentLocked($hostDocKey)
			|| !DocumentStateRepository::hasOpenTransaction())
		{
			return $this->failure('Placement advancement requires the document transaction.');
		}
		if (!$this->isEditorKey($editorKey) || !$this->isRevision($rev))
		{
			return $this->failure('Invalid Vibeoffice editor generation.');
		}
		$rejection = $this->stateRepository->getPlacementRejection($state, ['editorKey' => $editorKey, 'rev' => $rev]);
		if ($rejection !== null)
		{
			return (new Result())->setData(['accepted' => false, 'reason' => $rejection]);
		}
		$query = PlatformSessionTable::query()->setSelect(['ID'])
			->where('HOST_DOC_KEY', $hostDocKey)->where('STATUS', PlatformSessionTable::STATUS_ACTIVE)
			->whereNotNull('API_SESSION_ID')
			->where(Query::filter()->logic('or')->whereNull('REV')->where('REV', '<', $rev));
		foreach ($this->queryLocked($query) as $row)
		{
			$updated = PlatformSessionTable::update($row['ID'], [
				'EDITOR_KEY' => $editorKey, 'REV' => $rev, 'UPDATE_TIME' => new DateTime(),
			]);
			if (!$updated->isSuccess())
			{
				return (new Result())->addErrors($updated->getErrors());
			}
		}

		if ($includeRevoked && SharedSessionScope::version($state) === 1 && SharedEditingSchema::hasColumns())
		{
			$query = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
				->where('HOST_DOC_KEY', $hostDocKey)->where('STATUS', PlatformSessionTable::STATUS_TERMINATED)
				->where('ACCESS_REVOKE_STATE', 2)->whereNotNull('API_SESSION_ID')->whereNotNull('OPEN_TOKEN')
				->where(Query::filter()->logic('or')->whereNull('REV')->where('REV', '<', $rev));
			foreach ($this->queryLocked($query) as $row)
			{
				if (!$this->isAdmittedRevokedBinding($state, $row))
				{
					continue;
				}
				$updated = PlatformSessionTable::update($row['ID'], [
					'EDITOR_KEY' => $editorKey, 'REV' => $rev, 'UPDATE_TIME' => new DateTime(),
				]);
				if (!$updated->isSuccess())
				{
					return (new Result())->addErrors($updated->getErrors());
				}
			}
		}

		return (new Result())->setData(['accepted' => true]);
	}

	private function isAdmittedRevokedBinding(array $state, array $row): bool
	{
		$access = SharedSessionScope::access($row);

		return $row['HOST_DOC_KEY'] === $state['HOST_DOC_KEY']
			&& (int)$row['DOCUMENT_SESSION_ID'] > 0
			&& $this->normalizeUuid($row['API_SESSION_ID']) !== null
			&& $this->normalizeUuid($row['OPEN_TOKEN']) !== null
			&& preg_match('/^vp1_[a-f0-9]{32}$/D', $row['PLATFORM_USER_ID'] ?? '') === 1
			&& $access !== null && ($access['context']['schemaVersion'] ?? null) === 1
			&& ($access['context']['objectId'] ?? null) === (int)$state['OBJECT_ID']
			&& ($access['context']['versionId'] ?? null) === null
			&& ($access['context']['sourceType'] ?? null) === $access['sourceType']
			&& ($access['context']['sourceId'] ?? null) === $access['sourceId']
			&& in_array($access['sourceType'], ['internal', 'attached', 'external', 'unified'], true);	}

	/** Explicit UUID termination is authoritative in this host key, regardless of editor_key. */
	public function applyClosed(
		string $hostDocKey,
		array $terminated,
		array $retained,
		?string $editorKey = null,
		?int $rev = null,
		?array $finalSave = null,
		bool $addressed = true,
		bool $waitForUnboundPlacement = false,
	): Result
	{
		$terminated = $this->normalizeUuids($terminated);
		$retained = $this->normalizeUuids($retained);
		$hasPlacement = $editorKey !== null || $rev !== null;
		if ($terminated === null || $retained === null || array_intersect($terminated, $retained)
			|| ($hasPlacement && (!$this->isEditorKey($editorKey) || $rev === null || !$this->isRevision($rev))))
		{
			return $this->failure('Invalid Vibeoffice closed session lists.');
		}

		return $this->stateRepository->withLockedDocument($hostDocKey, function (array $state) use (
			$hostDocKey, $terminated, $retained, $editorKey, $rev, $hasPlacement, $finalSave, $addressed,
			$waitForUnboundPlacement,
		): Result {
			$adoptPlacement = $hasPlacement
				&& $this->stateRepository->acceptsPlacement($state, ['editorKey' => $editorKey, 'rev' => $rev]);
			$saveRecipients = array_fill_keys($finalSave['sessionIds'] ?? [], true);
			$sessionIds = [];
			$closed = false;
			$replayPending = false;
			$unboundCloseWaiting = false;
			$unboundClosePending = false;
			$hasPendingOpen = null;
			$legacyAddressed = $addressed && SharedSessionScope::version($state) === 0;
			foreach ([PlatformSessionTable::STATUS_TERMINATED => $terminated, PlatformSessionTable::STATUS_ACTIVE => $retained] as $status => $uuids)
			{
				foreach ($uuids as $uuid)
				{
					$saveFields = isset($saveRecipients[$uuid]) ? [
						'FINAL_SAVE_DELIVERY_ID' => $finalSave['deliveryId'],
						'FINAL_SAVE_SNAPSHOT_SEQ' => $finalSave['snapshotSeq'],
						'FINAL_SAVE_EDITOR_KEY' => $finalSave['editorKey'],
					] : [];
					$row = $this->findUuid($uuid);
					if ($row && $row['HOST_DOC_KEY'] !== $hostDocKey)
					{
						return $this->failure('Vibeoffice UUID belongs to another document.');
					}
					$unboundClose = $legacyAddressed && $status === PlatformSessionTable::STATUS_TERMINATED
						&& ($row['DOCUMENT_SESSION_ID'] ?? null) === null && ($row['OPEN_TOKEN'] ?? null) === null;
					if ($unboundClose && (!$row || $waitForUnboundPlacement))
					{
						$hasPendingOpen ??= $this->fetchLocked(
							PlatformSessionTable::query()->setSelect(['ID'])
								->where('HOST_DOC_KEY', $hostDocKey)
								->where('STATUS', PlatformSessionTable::STATUS_PENDING)
								->setLimit(1),
						) !== null;
						if ($hasPendingOpen)
						{
							// A recorded UUID defers proof only while the webhook cannot match the placement.
							$replayPending = $replayPending || !$row;
							$unboundClosePending = $unboundClosePending || ($row && $waitForUnboundPlacement);
							if ($waitForUnboundPlacement)
							{
								// The wait starts when the UUID becomes terminal, not when it was first retained.
								$created = $row && $row['STATUS'] === PlatformSessionTable::STATUS_TERMINATED
									? $row['CREATE_TIME'] : new DateTime();
								$unboundCloseWaiting = $unboundCloseWaiting || ($created instanceof DateTime
									&& time() - $created->getTimestamp() < self::UNBOUND_CLOSE_WAIT_SECONDS);
							}
						}
					}
					if ($row)
					{
						$fields = [];
						if ($adoptPlacement && !($unboundClose && $waitForUnboundPlacement)
							&& ($row['REV'] === null || (int)$row['REV'] <= $rev))
						{
							$fields = ['EDITOR_KEY' => $editorKey, 'REV' => $rev];
						}
						if ($status === PlatformSessionTable::STATUS_TERMINATED)
						{
							$sessionIds[] = (int)$row['DOCUMENT_SESSION_ID'];
							if ($saveFields && ($row['FINAL_SAVE_DELIVERY_ID'] !== null
								|| $row['FINAL_SAVE_SNAPSHOT_SEQ'] !== null
								|| $row['FINAL_SAVE_EDITOR_KEY'] !== null))
							{
								foreach ($saveFields as $field => $value)
								{
									$stored = $row[$field];
									if ($field === 'FINAL_SAVE_EDITOR_KEY' && $stored === null)
									{
										continue;
									}
									if ((is_int($value) && $stored !== null ? (int)$stored : $stored) !== $value)
									{
										return $this->failure('Vibeoffice final save reference changed.');
									}
								}
								if ($row['FINAL_SAVE_EDITOR_KEY'] !== null)
								{
									$saveFields = [];
								}
							}
							if ($row['STATUS'] !== PlatformSessionTable::STATUS_TERMINATED)
							{
								$fields['STATUS'] = $status;
								if ($unboundClose)
								{
									// An unbound terminal row is a tombstone; its age bounds the placement wait.
									$fields['CREATE_TIME'] = new DateTime();
								}
							}
							$fields += $saveFields;
							if ($legacyAddressed
								&& !$this->rememberAddressedOpenClosure($row, $replayPending))
							{
								return $this->failure('Could not record addressed Vibeoffice close.', self::ERROR_CODE_BUSY);
							}
						}
						if ($fields === [])
						{
							continue;
						}
						$result = PlatformSessionTable::update($row['ID'], $fields + ['UPDATE_TIME' => new DateTime()]);
					}
					else
					{
						$result = PlatformSessionTable::add([
							'HOST_DOC_KEY' => $hostDocKey,
							'API_SESSION_ID' => $uuid,
							'STATUS' => $status,
						] + $saveFields);
					}
					if (!$result->isSuccess())
					{
						return (new Result())->addErrors($result->getErrors());
					}
					$closed = $closed || $status === PlatformSessionTable::STATUS_TERMINATED;
				}
			}

			if ($closed)
			{
				$touch = DocumentStateTable::update((int)$state['ID'], ['UPDATED_TIME' => new DateTime()]);
				if (!$touch->isSuccess())
				{
					return (new Result())->addErrors($touch->getErrors());
				}
			}

			return (new Result())->setData([
				'sessionIds' => $this->eligibleSessionIds($sessionIds),
				'placementAccepted' => !$hasPlacement || $adoptPlacement,
				'addressedOpenReplayPending' => $replayPending,
				'unboundCloseWaiting' => $unboundCloseWaiting,
				'unboundClosePending' => $unboundClosePending,
			]);
		});
	}

	/** A marker without a UUID also fences late open responses from this exact editor generation. */
	public function terminateEditorGeneration(string $hostDocKey, string $editorKey, ?int $rev = null): Result
	{
		if (!$this->isEditorKey($editorKey) || !$this->isRevision($rev))
		{
			return $this->failure('Invalid Vibeoffice editor generation.');
		}

		return $this->stateRepository->withLockedDocument($hostDocKey, function (array $state) use (
			$hostDocKey, $editorKey, $rev,
		): Result {
			$query = $this->editorQuery($hostDocKey, $editorKey, $rev);
			$rows = $this->queryLocked($query);
			$sessionIds = [];
			$hasMarker = false;
			$closed = false;
			foreach ($rows as $row)
			{
				$hasMarker = $hasMarker || (!$row['API_SESSION_ID'] && !$row['OPEN_TOKEN'] && !$row['DOCUMENT_SESSION_ID']);
				$sessionIds[] = (int)$row['DOCUMENT_SESSION_ID'];
				if ($row['STATUS'] === PlatformSessionTable::STATUS_TERMINATED)
				{
					continue;
				}
				$result = PlatformSessionTable::update($row['ID'], [
					'STATUS' => PlatformSessionTable::STATUS_TERMINATED,
					'UPDATE_TIME' => new DateTime(),
				]);
				if (!$result->isSuccess())
				{
					return (new Result())->addErrors($result->getErrors());
				}
				$closed = true;
			}
			if (!$hasMarker)
			{
				$result = PlatformSessionTable::add([
					'HOST_DOC_KEY' => $hostDocKey,
					'EDITOR_KEY' => $editorKey,
					'REV' => $rev,
					'STATUS' => PlatformSessionTable::STATUS_TERMINATED,
				]);
				if (!$result->isSuccess())
				{
					return (new Result())->addErrors($result->getErrors());
				}
				$closed = true;
			}

			if ($closed)
			{
				$touch = DocumentStateTable::update((int)$state['ID'], ['UPDATED_TIME' => new DateTime()]);
				if (!$touch->isSuccess())
				{
					return (new Result())->addErrors($touch->getErrors());
				}
			}

			return (new Result())->setData(['sessionIds' => $this->eligibleSessionIds($sessionIds)]);
		});
	}

	/**
	 * Attribution survives revocation and cleanup through exact placement or an unambiguous confirmed subject.
	 * A save of an earlier room may also find its subject on a later placement: a close or a failover of a later
	 * room moves the bindings it names forward, while the opaque subject still belongs to one open only.
	 * A lost delivery supplies only the subject. Without a placement, all its bindings must agree on the actor.
	 */
	public function resolveActorForPlacement(
		string $hostDocKey,
		string $subject,
		?string $editorKey,
		?int $rev,
		?string $apiSessionId = null,
		bool $includeLaterPlacements = false,
		bool $requireCopyEligibility = false,
		?File $copyOriginal = null,
	): ?int
	{
		$subjectOnly = $editorKey === null && $rev === null && $apiSessionId === null;
		if ($hostDocKey === '' || strlen($hostDocKey) > 128
			|| preg_match('/^vp1_[a-f0-9]{32}$/D', $subject) !== 1
			|| (!$subjectOnly && (!$this->isEditorKey($editorKey) || !$this->isRevision($rev)))
			|| ($apiSessionId !== null && $this->normalizeUuid($apiSessionId) === null)
			|| !SharedEditingSchema::hasColumns())
		{
			return null;
		}

		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$state = $this->stateRepository->getByKey($hostDocKey);
			if (!$state || $state['HOST_DOC_KEY'] !== $hostDocKey || SharedSessionScope::version($state) !== 1)
			{
				return null;
			}

			$uuid = $apiSessionId === null ? null : $this->normalizeUuid($apiSessionId);
			$query = PlatformSessionTable::query()
				->setSelect([
					'ID', 'HOST_DOC_KEY', 'PLATFORM_USER_ID', 'ACTOR_USER_ID', 'EDITOR_KEY', 'REV',
					'API_SESSION_ID', 'OPEN_TOKEN', 'DOCUMENT_SESSION_ID',
				])
				->where('HOST_DOC_KEY', $hostDocKey)->where('PLATFORM_USER_ID', $subject)
				->whereIn('STATUS', [PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_TERMINATED])
				->where('ACTOR_USER_ID', '>', 0)->where('DOCUMENT_SESSION_ID', '>', 0)
				->whereNotNull('API_SESSION_ID')->whereNotNull('OPEN_TOKEN')
			;
			if ($requireCopyEligibility)
			{
				$query->addSelect('ACCESS_REVOKE_STATE');
				if ($copyOriginal !== null)
				{
					$query->addSelect('ACCESS_CONTEXT')
						->addSelect('ACCESS_CONTEXT_HASH')
						->addSelect('ACCESS_SOURCE_TYPE')
						->addSelect('ACCESS_SOURCE_ID')
						->addSelect('ACCESS_EXPIRES_AT')
					;
				}
			}
			if ($uuid !== null)
			{
				$query->where('API_SESSION_ID', $uuid);
			}

			$passes = match (true)
			{
				$subjectOnly => ['all'],
				$uuid !== null => ['exact'],
				$includeLaterPlacements => ['exact', 'earlier', 'later'],
				default => ['exact', 'earlier'],
			};
			foreach ($passes as $pass)
			{
				$exact = $pass === 'exact';
				$placementQuery = clone $query;
				if ($exact)
				{
					$placementQuery->where('EDITOR_KEY', $editorKey)->where('REV', $rev);
				}
				elseif ($pass !== 'all')
				{
					$placementQuery->whereNotNull('REV')->where('REV', $pass === 'earlier' ? '<=' : '>', $rev);
				}
				$actorId = null;
				$lastId = 0;
				do
				{
					$page = (clone $placementQuery)->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(100);
					$rows = DocumentStateRepository::hasOpenTransaction() ? $this->queryLocked($page) : $page->fetchAll();
					foreach ($rows as $row)
					{
						$lastId = (int)$row['ID'];
						// SQL collations may compare distinct subject, key and editor strings as equal.
						if ($row['HOST_DOC_KEY'] !== $hostDocKey || $row['PLATFORM_USER_ID'] !== $subject
							|| ($subjectOnly && (!$this->isEditorKey($row['EDITOR_KEY']) || !$this->isRevision((int)$row['REV'])))
							|| ($exact && ($row['EDITOR_KEY'] !== $editorKey || (int)$row['REV'] !== $rev))
							|| ($pass === 'earlier' && ($row['REV'] === null || (int)$row['REV'] > $rev))
							|| ($pass === 'later' && ($row['REV'] === null || (int)$row['REV'] <= $rev))
							|| $this->normalizeUuid($row['API_SESSION_ID']) === null
							|| $this->normalizeUuid($row['OPEN_TOKEN']) === null
							|| ($uuid !== null && $row['API_SESSION_ID'] !== $uuid))
						{
							continue;
						}
						$candidate = (int)$row['ACTOR_USER_ID'];
						if (($actorId !== null && $actorId !== $candidate)
							|| ($requireCopyEligibility && !$this->canCopyForBinding($row, $state, $copyOriginal)))
						{
							return null;
						}
						$actorId = $candidate;
					}
				}
				while (count($rows) === 100);
				if ($actorId !== null)
				{
					return $actorId;
				}
			}

			return null;
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function canCopyForBinding(array $binding, array $state, ?File $original): bool
	{
		$sessionId = (int)$binding['DOCUMENT_SESSION_ID'];
		$session = DocumentStateRepository::hasOpenTransaction()
			? $this->fetchLockedSession($sessionId) : DocumentSession::loadById($sessionId);
		// Permanent deletion can remove the local session while keeping the binding as attribution proof.
		if ($session === null && (int)$binding['ACCESS_REVOKE_STATE'] !== 0)
		{
			return false;
		}
		if (
			$session !== null
			&& ((int)$session->getObjectId() !== (int)$state['OBJECT_ID']
				|| $session->getService() !== DocumentService::Vibeoffice
				|| !$session->isEdit() || $session->isVersion()
				|| HostDocumentKey::resolve($session) !== $state['HOST_DOC_KEY']
				|| ($session->isDropPending() && !$session->isDropPendingKeepingSave()))
		)
		{
			return false;
		}
		if ($original === null)
		{
			return true;
		}
		if ((int)$original->getRealObjectId() !== (int)$state['OBJECT_ID'])
		{
			return false;
		}
		$context = $original->getStorage()->getProxyType()->getSecurityContextByUser((int)$binding['ACTOR_USER_ID']);
		if ($original->canRead($context))
		{
			return true;
		}

		// A later opening by this actor may have attached the same file to a different entity.
		$attachedId = $session?->getContext()?->getAttachedObjectId();
		$access = $attachedId === null ? null : SharedSessionScope::access($binding);

		return $access !== null && ($access['context']['attachedObjectId'] ?? null) === $attachedId
			&& ($access['context']['objectId'] ?? null) === (int)$state['OBJECT_ID'] && $session->canRead($context);
	}

	public function hasLiveSessions(int $documentSessionId): bool
	{
		return (bool)$this->fetchLocked(PlatformSessionTable::query()
			->setSelect(['ID'])
			->where('DOCUMENT_SESSION_ID', $documentSessionId)
			->where($this->liveFilter())
			->setLimit(1));
	}

	public function hasLiveSessionsForHash(string $externalHash): bool
	{
		$sessions = DocumentSessionTable::query()
			->setSelect(['ID'])
			->where('EXTERNAL_HASH', $externalHash)
			->where('SERVICE', DocumentService::Vibeoffice->value);

		return (bool)$this->fetchLocked(PlatformSessionTable::query()
			->setSelect(['ID'])
			->whereIn('DOCUMENT_SESSION_ID', $sessions)
			->where($this->liveFilter())
			->setLimit(1));
	}

	/** Mapped local IDs except refused; callers must check liveness before finalizing them. */
	public function getSessionIds(string $hostDocKey, ?string $editorKey = null): array
	{
		$query = PlatformSessionTable::query()->setSelect(['DOCUMENT_SESSION_ID'])
			->where('HOST_DOC_KEY', $hostDocKey)->where('STATUS', '!=', PlatformSessionTable::STATUS_REFUSED)
		;
		if ($editorKey !== null)
		{
			$query->where('EDITOR_KEY', $editorKey);
		}

		return array_values(array_unique(array_filter(array_map(
			static fn(array $row): int => (int)$row['DOCUMENT_SESSION_ID'],
			$query->fetchAll(),
		))));
	}

	/** Batches are a memory bound, not a limit on retained history. */
	public function getSessionIdBatches(
		string $hostDocKey,
		?string $editorKey = null,
		?int $rev = null,
		bool $confirmedOnly = false,
	): \Generator {
		$lastId = 0;
		do
		{
			$query = PlatformSessionTable::query()->setSelect(['ID', 'DOCUMENT_SESSION_ID'])
				->where('HOST_DOC_KEY', $hostDocKey)->whereNotNull('DOCUMENT_SESSION_ID')
				->where('STATUS', '!=', PlatformSessionTable::STATUS_REFUSED)
				->where('ID', '>', $lastId)->setOrder(['ID' => 'ASC'])->setLimit(100);
			if ($editorKey !== null)
			{
				$query->where('EDITOR_KEY', $editorKey)->where('REV', $rev);
			}
			if ($confirmedOnly)
			{
				$query->where('API_SESSION_ID', '!=', '')->whereIn('STATUS', [
					PlatformSessionTable::STATUS_ACTIVE,
					PlatformSessionTable::STATUS_TERMINATED,
				]);
			}
			$rows = $query->fetchAll();
			if ($rows)
			{
				$lastId = (int)end($rows)['ID'];
				yield array_values(array_unique(array_map('intval', array_column($rows, 'DOCUMENT_SESSION_ID'))));
			}
		}
		while (count($rows) === 100);
	}

	public function getRecipientSessionIds(string $hostDocKey, string $editorKey, int $rev): array
	{
		$queries = [
			PlatformSessionTable::query()->where('HOST_DOC_KEY', $hostDocKey)->where($this->liveFilter()),
			$this->editorQuery($hostDocKey, $editorKey, $rev)->whereIn('STATUS', [
				PlatformSessionTable::STATUS_ACTIVE, PlatformSessionTable::STATUS_PENDING, PlatformSessionTable::STATUS_TERMINATED,
			]),
		];
		$ids = [];
		foreach ($queries as $query)
		{
			$rows = $query->setSelect(['DOCUMENT_SESSION_ID'])->setDistinct()
				->whereNotNull('DOCUMENT_SESSION_ID')->fetchAll();
			foreach ($rows as $row)
			{
				$id = (int)$row['DOCUMENT_SESSION_ID'];
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	/** A cancelled HTTP attempt alone does not prove that its local session is terminal. */
	public function getTerminatedSessionIds(array $sessionIds): array
	{
		if ($sessionIds === [])
		{
			return [];
		}
		$rows = PlatformSessionTable::query()->setSelect(['DOCUMENT_SESSION_ID'])
			->whereIn('DOCUMENT_SESSION_ID', $sessionIds)
			->where('STATUS', PlatformSessionTable::STATUS_TERMINATED)
			->whereNotNull('API_SESSION_ID')->fetchAll();

		return array_values(array_unique(array_map('intval', array_column($rows, 'DOCUMENT_SESSION_ID'))));
	}

	protected function rememberTokenSessionId(string $openToken, int $sessionId): void
	{
		$this->tokenSessionIds[$openToken] = $sessionId;
	}

	public function isLegacyTerminalToken(DocumentSession $session, string $openToken): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$recovery = $vo['openRecovery'][$openToken] ?? null;

		return ($vo['legacyTerminalTokens'][$openToken] ?? false) === true
			|| (is_array($recovery) && ($recovery['legacyTerminal'] ?? false) === true);
	}

	private function missingOpenTokenFailure(string $openToken): Result
	{
		$sessionId = $this->tokenSessionIds[$openToken] ?? null;
		$session = $sessionId === null ? null : DocumentSession::loadById($sessionId);
		if ($session !== null && $this->isLegacyTerminalToken($session, $openToken))
		{
			return $this->failure('The Vibeoffice session was closed while opening.', 'vibeoffice_session_closed');
		}

		return $this->failure('Vibeoffice open reservation was not found.');
	}

	private function withOpenToken(string $openToken, callable $mutation): Result
	{
		if (!$this->normalizeUuid($openToken))
		{
			return $this->failure('Invalid Vibeoffice open token.');
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = PlatformSessionTable::query()->setSelect(['HOST_DOC_KEY'])->where('OPEN_TOKEN', $openToken)->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		if (!$row)
		{
			return $this->missingOpenTokenFailure($openToken);
		}

		return $this->stateRepository->withLockedDocument($row['HOST_DOC_KEY'], function (array $state, ?File $lockedFile) use ($openToken, $mutation): Result {
			$row = $this->fetchLocked(PlatformSessionTable::query()
				->setSelect(SharedEditingSchema::sessionFields())->where('OPEN_TOKEN', $openToken));

			return $row
				? $mutation($row, $state, $lockedFile)
				: $this->missingOpenTokenFailure($openToken);
		});
	}

	private function completionResult(array $row, int $sessionId): Result
	{
		return (new Result())->setData([
			'terminal' => $row['STATUS'] === PlatformSessionTable::STATUS_TERMINATED,
			'configAllowed' => (int)($row['ACCESS_REVOKE_STATE'] ?? 0) === 0,
			'sessionIds' => $this->eligibleSessionIds([$sessionId]),
			'hostDocKey' => $row['HOST_DOC_KEY'],
		]);
	}

	private function liveFilter(): \Bitrix\Main\ORM\Query\Filter\ConditionTree
	{
		return Query::filter()->logic('or')
			->where('STATUS', PlatformSessionTable::STATUS_ACTIVE)
			->where('STATUS', PlatformSessionTable::STATUS_PENDING);
	}

	private function rememberAddressedOpenClosure(array $row, bool &$replayPending = false): bool
	{
		$token = $row['OPEN_TOKEN'];
		$id = (int)$row['DOCUMENT_SESSION_ID'];
		if (!$token || $id <= 0 || $row['SHORT_LINK_ID'] !== null)
		{
			return true;
		}
		$session = $this->fetchLockedSession($id);
		if (!$session || !$session->isActive() || (int)$session->getExternalLinkId() > 0)
		{
			return true;
		}
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$state = $this->readAttemptState($vo, $token);
		if (!is_array($state) || $state['outstanding'] === 0 || !OpenAttemptState::isLatestToken($vo, $token))
		{
			return true;
		}

		$replayPending = true;
		$snapshot = $vo[self::OPEN_REPLAY_BODY] ?? null;
		if (($snapshot['token'] ?? null) !== $token || !is_array($snapshot['body'] ?? null))
		{
			// Older carriers keep their send debt, but may close without a replayable body.
			return true;
		}

		return (new DocumentSessionManager())->persistOpenAttemptTransition(
			$session,
			static function (array $metadata) use ($token, $row): ?array {
				$closures = $metadata[self::ADDRESSED_CLOSE] ?? [];
				if (!is_array($closures))
				{
					return null;
				}
				$closures[$token] = $row['API_SESSION_ID'];
				$metadata[self::ADDRESSED_CLOSE] = $closures;

				return $metadata;
			},
			sessionRowLocked: true,
		);
	}

	private function isAddressedOpenClosure(array $vo, array $row): bool
	{
		return $row['STATUS'] === PlatformSessionTable::STATUS_TERMINATED
			&& is_string($row['API_SESSION_ID'])
			&& ($vo[self::ADDRESSED_CLOSE][$row['OPEN_TOKEN']] ?? null) === $row['API_SESSION_ID'];
	}

	public function canContinueAddressedOpen(DocumentSession $session): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$token = OpenAttemptState::readLastToken($vo);
		if ($token === null || !isset($vo[self::ADDRESSED_CLOSE][$token]))
		{
			return false;
		}
		$state = $this->readAttemptState($vo, $token);

		return is_array($state) && $state['candidate'] !== OpenAttemptState::CANDIDATE_EXPIRED
			&& ($state['outstanding'] > 0 || $this->isRecoverableClosedState($state));
	}

	public function isAddressedOpenOutsideReplayWindow(DocumentSession $session): bool
	{
		$vo = DocumentSessionManager::extractVoMetadata($session);
		$token = OpenAttemptState::readLastToken($vo);
		$uuid = $token !== null ? ($vo[self::ADDRESSED_CLOSE][$token] ?? null) : null;
		if (!is_string($uuid))
		{
			return false;
		}
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			$row = PlatformSessionTable::query()->setSelect(['CREATE_TIME'])
				->where('OPEN_TOKEN', $token)
				->where('API_SESSION_ID', $uuid)
				->where('DOCUMENT_SESSION_ID', (int)$session->getId())
				->where('HOST_DOC_KEY', HostDocumentKey::resolve($session))
				->where('STATUS', PlatformSessionTable::STATUS_TERMINATED)
				->fetch();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		$created = $row['CREATE_TIME'] ?? null;

		return !$created instanceof DateTime
			|| time() - $created->getTimestamp() >= self::OPEN_TOKEN_MAX_AGE_SECONDS;
	}

	private function eligibleSessionIds(array $sessionIds): array
	{
		return array_values(array_filter(array_unique($sessionIds), fn(int $id): bool => $id > 0 && !$this->hasLiveSessions($id)));
	}

	private function findUuid(string $uuid): ?array
	{
		return $this->fetchLocked(PlatformSessionTable::query()
			->setSelect(SharedEditingSchema::sessionFields())->where('API_SESSION_ID', $uuid));
	}

	private function editorQuery(string $hostDocKey, string $editorKey, ?int $rev): Query
	{
		$query = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', $hostDocKey)->where('EDITOR_KEY', $editorKey)
		;
		if ($rev !== null)
		{
			$query->where('REV', $rev);
		}

		return $query;
	}

	private function isEditorGenerationTerminated(string $hostDocKey, string $editorKey, ?int $rev): bool
	{
		$revision = Query::filter()->whereNull('REV');
		if ($rev !== null)
		{
			$revision->logic('or')->where('REV', $rev);
		}
		$query = $this->editorQuery($hostDocKey, $editorKey, null)->setSelect(['ID'])
			->whereNull('API_SESSION_ID')->whereNull('OPEN_TOKEN')->whereNull('DOCUMENT_SESSION_ID')
			->where('STATUS', PlatformSessionTable::STATUS_TERMINATED)->where($revision)->setLimit(1);

		return $this->fetchLocked($query) !== null;
	}

	private function fetchLocked(Query $query): ?array
	{
		return DocumentStateRepository::fetchForUpdate($query);
	}

	private function queryLocked(Query $query): array
	{
		return DocumentStateRepository::fetchAllForUpdate($query);
	}

	private function normalizeUuid(mixed $uuid): ?string
	{
		return is_string($uuid) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/Di', $uuid)
			? strtolower($uuid) : null;
	}

	private function normalizeUuids(array $uuids): ?array
	{
		if (count($uuids) > self::MAX_EVENT_SESSIONS)
		{
			return null;
		}
		$result = [];
		foreach ($uuids as $uuid)
		{
			$uuid = $this->normalizeUuid($uuid);
			if (!$uuid)
			{
				return null;
			}
			$result[$uuid] = $uuid;
		}

		return array_values($result);
	}

	private function isEditorKey(mixed $editorKey): bool
	{
		return is_string($editorKey) && $editorKey !== '' && strlen($editorKey) <= 255;
	}

	private function isRevision(mixed $rev): bool
	{
		return $rev === null || (is_int($rev) && $rev >= 0 && $rev <= 2_147_483_647);
	}

	private function unresolved(string $message): Result
	{
		return $this->failure($message, self::ERROR_CODE_OPEN_UNRESOLVED);
	}

	private function expiredAttemptRefusal(
		array $row,
		string $status,
		?array $vo = null,
		bool $replaceable = false,
	): Result
	{
		$state = null;
		if ($vo !== null)
		{
			try
			{
				$state = $this->readAttemptState($vo, (string)$row['OPEN_TOKEN']);
			}
			catch (\TypeError)
			{
				// Corrupt metadata must not replace an already established expiry refusal.
			}
		}

		return $this->attemptRefusal(
			'Vibeoffice open operation expired.',
			self::ERROR_CODE_OPEN_EXPIRED,
			$row['CREATE_TIME'] instanceof DateTime ? 'token_expired' : 'token_age_unknown',
			$status,
			$state,
			replaceable: $replaceable && is_array($state) && $state['outstanding'] > 0,
		);
	}

	private function attemptRefusal(
		string $message,
		string $code,
		string $reason,
		string $status,
		array|false|null $state = null,
		?bool $fingerprintMatches = null,
		bool $replaceable = false,
	): Result
	{
		$result = $this->failure(
			$message,
			$code,
			$replaceable ? [self::ERROR_DATA_SESSION_REPLACEABLE => true] : [],
		);
		$this->openRefusalDiagnostics ??= new \WeakMap();
		$this->openRefusalDiagnostics[$result] = [
			'registry_reason' => $reason,
			'registry_status' => $status,
			'registry_outstanding' => is_array($state) ? $state['outstanding'] : null,
			'registry_fingerprint_present' => is_array($state) && array_key_exists('fingerprint', $state)
				? $state['fingerprint'] !== null
				: null,
			'registry_fingerprint_matches' => $fingerprintMatches,
		];

		return $result;
	}

	public function getOpenRefusalDiagnostics(Result $result): ?array
	{
		return $this->openRefusalDiagnostics[$result] ?? null;
	}

	public static function isReplaceableExpiredOpen(Result $result): bool
	{
		foreach ($result->getErrors() as $error)
		{
			$data = $error->getCustomData();
			if (
				$error->getCode() === self::ERROR_CODE_OPEN_EXPIRED
				&& is_array($data)
				&& ($data[self::ERROR_DATA_SESSION_REPLACEABLE] ?? null) === true
			)
			{
				return true;
			}
		}

		return false;
	}

	private function failure(string $message, string $code = self::ERROR_CODE_FAILED, array $customData = []): Result
	{
		return (new Result())->addError(new Error($message, $code, $customData ?: null));
	}
}
