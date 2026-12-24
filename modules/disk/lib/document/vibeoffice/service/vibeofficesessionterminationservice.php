<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\DocumentEditorUser;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\BoundedSessionTerminationService;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientFactory;
use Bitrix\Disk\Document\Vibeoffice\Clients\ProtocolClientInterface;
use Bitrix\Disk\Document\Vibeoffice\Clients\RevokeDeadlineClientInterface;
use Bitrix\Disk\Document\Vibeoffice\HostDocumentKey;
use Bitrix\Disk\Document\Vibeoffice\AccessRevocation;
use Bitrix\Disk\Document\Vibeoffice\DocumentStateRepository;
use Bitrix\Disk\Document\Vibeoffice\SessionRegistry;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingSchema;
use Bitrix\Disk\Document\Vibeoffice\SharedEditingAccess;
use Bitrix\Disk\Document\Models\DocumentSessionContext;
use Bitrix\Disk\Document\Vibeoffice\SharedAccessMaintenance;
use Bitrix\Disk\Document\Vibeoffice\SharedSessionScope;
use Bitrix\Disk\Document\Vibeoffice\DocumentSessionManager;
use Bitrix\Disk\Document\Vibeoffice\Models\PlatformSessionTable;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\FileTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Document\Vibeoffice\UnifiedLinkSourceRevision;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\UserTable;
use Psr\Container\NotFoundExceptionInterface;

/**
 * Revokes persisted access contexts while retaining shared editing content carriers.
 *
 * A pass bounded in time limits and repeats it ({@see BoundedSessionTerminationService}): the time is asked before
 * every request to the platform. A legacy session whose grant the platform did not revoke waits for the repeated
 * revoke in the status of a session waiting for its drop when the caller repeats the termination; a binding of the
 * shared scheme is repeated by the maintenance of the scheme itself, see {@see SharedAccessMaintenance}.
 */
class VibeofficeSessionTerminationService implements BoundedSessionTerminationService
{
	/**
	 * Seconds an open of the same key and user not answered by the platform yet puts the repeated revoke off: longer
	 * than any open lasts, shorter than a round of the agent of the repeats, so an open left unfinished costs a round
	 * at most.
	 */
	public const REOPENING_WINDOW = 300;
	private const REOPENING_GRANTED = 'granted';
	private const REOPENING_IN_FLIGHT = 'in_flight';
	/** Seconds a repeated revoke waits for the lock of the document an open of it may hold. */
	private const REPEATED_REVOKE_LOCK_TIMEOUT = 1;
	/**
	 * Seconds the opens of the key and user are refused for while a repeated revoke is sent: longer than the client
	 * waits for the platform, see ProtocolClient::buildHttpClient().
	 */
	public const REVOKE_IN_FLIGHT_SECONDS = 30;
	/** Seconds of {@see self::REVOKE_IN_FLIGHT_SECONDS} the revoke itself may take. */
	private const REVOKE_IN_FLIGHT_MARGIN = 5;
	private const STEP_DONE = 'done';
	private const STEP_SEND = 'send';
	private const STEP_STOP = 'stop';

	private readonly ProtocolClientInterface $protocolClient;
	private bool $hasSessionsLeftOpen = false;
	private bool $keepsSessionsOnFailedDrop = false;
	private ?\Closure $mayStartDrop = null;
	private ?float $dropDeadline = null;
	private bool $wasInterrupted = false;

	/**
	 * @throws ConfigurationException when the vibeoffice client cannot be assembled
	 * @throws ObjectNotFoundException
	 * @throws NotFoundExceptionInterface
	 */
	public function __construct(
		private readonly BaseObject $object,
	)
	{
		$this->protocolClient = ProtocolClientFactory::create();
	}

	public function terminateSessionsWithInsufficientRights(): void
	{
		$sessionsToTerminate = $this->getSessionsToTerminate();
		$this->finishSessions($sessionsToTerminate);
	}

	/**
	 * Ends every active session of the file whatever the rights are, by the way the sessions picked by the rights are,
	 * and repeats the revoke of the legacy sessions waiting for it. A legacy session left waiting keeps the save of
	 * its editor, as a session of OnlyOffice left waiting by the trash does.
	 */
	public function terminateAllSessions(): void
	{
		if (!$this->object instanceof File)
		{
			$this->resetOutcome();

			return;
		}

		$this->finishSessions($this->findOpenSessions(), keepsFinalSave: true);
	}

	/**
	 * Keeps the record of a legacy session whose grant the platform did not revoke for a caller which repeats the
	 * termination later: it waits for the repeated revoke as {@see DocumentSession::STATUS_DROP_PENDING}, or as
	 * {@see DocumentSession::STATUS_DROP_PENDING_KEEPS_SAVE} after {@see terminateAllSessions()}. Without it the
	 * session is deleted, as before the repeats.
	 */
	public function keepSessionsOnFailedDrop(): void
	{
		$this->keepsSessionsOnFailedDrop = true;
	}

	/**
	 * Asks before every request to the platform whether there is still time for it: the revoke of a legacy grant and
	 * the processing of a binding of the shared scheme. A binding is marked for the revoke whatever the time, so the
	 * maintenance of the scheme sends the revokes the time did not reach. The legacy sessions still active come
	 * before those waiting for a repeated revoke: when the time runs out on them the termination tells so, see
	 * {@see wasInterrupted()}; the waiting sessions the time did not reach count as left open.
	 *
	 * The processing of a binding started in time waits for the lock of the document and for the platform no longer
	 * than the deadline: a binding the deadline cut off stays marked, and the maintenance of the scheme repeats it.
	 *
	 * @param \Closure $mayStartDrop `fn(): bool`
	 * @param float|null $deadline a timestamp of microtime(true)
	 */
	public function limitDropsBy(\Closure $mayStartDrop, ?float $deadline = null): void
	{
		$this->mayStartDrop = $mayStartDrop;
		$this->dropDeadline = $deadline;
	}

	public function wasInterrupted(): bool
	{
		return $this->wasInterrupted;
	}

	/**
	 * Tells whether the last termination left legacy sessions open because the platform did not revoke a grant.
	 */
	public function hasSessionsLeftOpen(): bool
	{
		return $this->hasSessionsLeftOpen;
	}

	private function resetOutcome(): void
	{
		$this->hasSessionsLeftOpen = false;
		$this->wasInterrupted = false;
	}

	private function mayStartRequest(): bool
	{
		return $this->mayStartDrop === null || ($this->mayStartDrop)();
	}

	/**
	 * The deadline of the pass on the monotonic clock the processing of a binding counts its waits by.
	 */
	private function getMonotonicDropDeadline(): ?float
	{
		if ($this->dropDeadline === null)
		{
			return null;
		}

		return hrtime(true) / 1e9 + ($this->dropDeadline - microtime(true));
	}

	/**
	 * The active sessions are read as before the repeats, in no order asked for: the checks of the shared access go
	 * over them in the order of the database. Those waiting for a repeated revoke come after them as a queue, see
	 * DocumentSessionTable::postponeDropPending().
	 *
	 * @return DocumentSession[]
	 */
	private function findOpenSessions(): array
	{
		$active = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::Vibeoffice->value,
				'=OBJECT_ID' => $this->object->getId(),
				'=STATUS' => DocumentSession::STATUS_ACTIVE,
			],
		]);
		if (!$this->keepsSessionsOnFailedDrop)
		{
			// the sessions waiting for their revoke are repeated by the pass which left them, with its time limit
			return $active;
		}
		$waiting = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::Vibeoffice->value,
				'=OBJECT_ID' => $this->object->getId(),
				'@STATUS' => DocumentSessionTable::DROP_PENDING_STATUSES,
			],
			'order' => ['CREATE_TIME' => 'ASC', 'ID' => 'ASC'],
		]);

		return [...$active, ...$waiting];
	}

	/**
	 * @param DocumentSession[] $sessionsToTerminate
	 * @param bool $keepsFinalSave a legacy session left waiting for its revoke keeps the save of its editor
	 */
	private function finishSessions(array $sessionsToTerminate, bool $keepsFinalSave = false): void
	{
		$this->resetOutcome();
		if (empty($sessionsToTerminate))
		{
			return;
		}

		$legacy = [];
		$repository = new DocumentStateRepository();
		foreach ($sessionsToTerminate as $session)
		{
			$key = HostDocumentKey::resolve($session);
			$state = $repository->getByKey($key);
			if (!$state || SharedSessionScope::version($state) === 0 || $session->isDropPending())
			{
				$legacy[] = $session;

				continue;
			}
			if (SharedSessionScope::version($state) !== 1)
			{
				continue;
			}
			$marked = $repository->withLockedDocument($key, function () use ($session, $key, $repository): Result {
				$ids = [];
				$registry = new SessionRegistry($repository);
				$rows = DocumentStateRepository::fetchAllForUpdate(PlatformSessionTable::query()
					->setSelect(SharedEditingSchema::sessionFields())->where('HOST_DOC_KEY', $key)
					->where('DOCUMENT_SESSION_ID', (int)$session->getId()));
				foreach ($rows as $row)
				{
					if (!SharedSessionScope::matchesGrantBinding($session, $row))
					{
						continue;
					}
					$result = $registry->markRevokeLocked($row);
					if (!$result->isSuccess())
					{
						return $result;
					}
					if ($result->getData()['pending'])
					{
						$ids[] = (int)$row['ID'];
					}
				}

				return (new Result())->setData(['registryIds' => $ids]);
			});
			$this->processMarked($marked, $repository, isLimited: true);
		}
		$this->finishLegacySessions($legacy, $keepsFinalSave);
	}

	/**
	 * Revokes the grant of every legacy session; a session whose grant the platform revoked is deleted.
	 *
	 * @param DocumentSession[] $sessions the active sessions first
	 */
	private function finishLegacySessions(array $sessions, bool $keepsFinalSave): void
	{
		$repository = new DocumentStateRepository();
		$busyKeys = [];
		foreach ($sessions as $session)
		{
			if (!$session->isDropPending())
			{
				if (!$this->mayStartRequest())
				{
					// still active: the next termination finds it again
					$this->wasInterrupted = true;

					break;
				}
				$this->sendLegacyRevoke($session, $keepsFinalSave);

				continue;
			}

			// a revoke of rights takes the save away from a session the trash left waiting, unless the file is still in
			// the trash, as for OnlyOffice: at once, whether this pass sends the revoke or leaves it to a later round
			// or to a revoke of the trash in flight
			if ($session->isDropPendingKeepingSave() && !$keepsFinalSave && !$this->object->isDeleted())
			{
				$session->setAsDropPendingAfterRevoke();
			}
			if ($this->dropDeadline !== null
				&& microtime(true) + self::REPEATED_REVOKE_LOCK_TIMEOUT > $this->dropDeadline)
			{
				// no time to wait for the lock: a later round goes on from this session
				$this->hasSessionsLeftOpen = true;

				break;
			}
			$key = HostDocumentKey::resolve($session);
			// the opens of the key are reserved under the lock of the document: the registry is read and the revoke is
			// announced to them under it, see SessionRegistry::reserveOpen()
			$prepared = isset($busyKeys[$key]) ? null : $repository->withDocumentLockOnly(
				$key,
				fn(): Result => $this->prepareRepeatedRevoke($session),
				self::REPEATED_REVOKE_LOCK_TIMEOUT,
			);
			if (!$prepared?->isSuccess())
			{
				// an open of the document may be being reserved now: a later round sees how it has ended, and the other
				// sessions of the key do not wait for the lock again
				$busyKeys[$key] = true;
				$this->hasSessionsLeftOpen = true;
				if ($this->keepsSessionsOnFailedDrop)
				{
					DocumentSessionTable::postponeDropPending((int)$session->getId());
				}

				continue;
			}
			$step = $prepared->getData()['step'];
			if ($step === self::STEP_STOP)
			{
				break;
			}
			if ($step === self::STEP_SEND)
			{
				// out of the lock: the opens of the pair are refused until the revoke is over
				$this->sendLegacyRevoke($session, $keepsFinalSave, $prepared->getData()['mark']);
			}
		}
	}

	/**
	 * Under the lock of the document: decides on the repeated revoke of a waiting session by the registry of the opens
	 * and, when the revoke is to be sent, makes the opens of the pair refused while it is in flight.
	 *
	 * @return Result with 'step', one of self::STEP_*, and for self::STEP_SEND the 'mark' of the revoke in flight
	 */
	private function prepareRepeatedRevoke(DocumentSession $session): Result
	{
		return (new Result())->setData($this->decideRepeatedRevoke($session));
	}

	/**
	 * @return array{step: string, mark?: DateTime}
	 */
	private function decideRepeatedRevoke(DocumentSession $session): array
	{
		$reopening = $this->findReopening($session);
		if ($reopening === self::REOPENING_GRANTED)
		{
			// the grant belongs to the session opened again now: the end of that session takes care of it
			$this->deleteLegacySession($session);

			return ['step' => self::STEP_DONE];
		}
		if ($reopening === self::REOPENING_IN_FLIGHT)
		{
			// the platform may take the open before the revoke; a later round sees how the open has ended
			$this->hasSessionsLeftOpen = true;
			if ($this->keepsSessionsOnFailedDrop)
			{
				DocumentSessionTable::postponeDropPending((int)$session->getId());
			}

			return ['step' => self::STEP_DONE];
		}
		if (!$this->mayStartRequest())
		{
			$this->hasSessionsLeftOpen = true;

			return ['step' => self::STEP_STOP];
		}

		$mark = DocumentSessionTable::markDropRevokeInFlight((int)$session->getId(), self::REVOKE_IN_FLIGHT_SECONDS);
		if ($mark === null)
		{
			// a concurrent pass is sending the revoke of the session, which is still waiting until that one is over,
			// or the session is gone or ended and has nothing to revoke any more
			$this->hasSessionsLeftOpen = $this->hasSessionsLeftOpen || $this->isLeftWaiting($session);

			return ['step' => self::STEP_DONE];
		}

		return ['step' => self::STEP_SEND, 'mark' => $mark];
	}

	/**
	 * @param DateTime|null $mark the mark of the repeated revoke of a waiting session in flight, see
	 *     DocumentSessionTable::markDropRevokeInFlight()
	 */
	private function sendLegacyRevoke(DocumentSession $session, bool $keepsFinalSave, ?DateTime $mark = null): void
	{
		$revoked = $this->revokeGrant($session);
		if (!$revoked->isSuccess())
		{
			$this->hasSessionsLeftOpen = true;
			if ($session->isDropPending())
			{
				// a waiting session is never given up: only a revoke taken ends it; to the end of the queue, so that
				// the next round tries the others before this one again, which also lets the opens of the pair in
				if ($mark !== null)
				{
					DocumentSessionTable::endDropRevokeInFlight((int)$session->getId(), $mark);
				}
				else
				{
					DocumentSessionTable::postponeDropPending((int)$session->getId());
				}

				return;
			}
			if ($this->keepsSessionsOnFailedDrop
				&& ($session->setAsDropPendingUnlessEnded($keepsFinalSave) || $this->isLeftWaiting($session)))
			{
				return;
			}
			$ended = $this->keepsSessionsOnFailedDrop ? null : DocumentSessionTable::changeStatusUnlessTerminal(
				(int)$session->getId(),
				DocumentSession::STATUS_TERMINATED,
			);
			if (!$this->keepsSessionsOnFailedDrop && $ended !== DocumentSession::STATUS_TERMINATED)
			{
				// a concurrent pass has left the session waiting for its repeated revoke, or it is gone: the record is
				// not this caller's to delete
				return;
			}
		}

		// at once: an edit session still in the table proves a legacy save of its key while other revokes go on
		$this->deleteLegacySession($session);
	}

	/**
	 * Idempotent: the platform returns 204 even without an active grant. A client able to take a deadline gets the one
	 * of the pass; a repeated revoke ends before the opens of its pair are let in again.
	 */
	private function legacyGrantSubject(DocumentSession $session): string
	{
		return isset(DocumentSessionManager::extractVoMetadata($session)['viewKey'])
			? SharedSessionScope::viewSubject($session) : (string)$session->getUserId();
	}

	private function revokeGrant(DocumentSession $session): Result
	{
		$key = HostDocumentKey::resolve($session);
		$userId = $this->legacyGrantSubject($session);
		if (!$this->protocolClient instanceof RevokeDeadlineClientInterface)
		{
			return $this->protocolClient->revokeGrant($key, $userId);
		}
		$deadline = $this->getMonotonicDropDeadline();
		if ($session->isDropPending())
		{
			$announced = hrtime(true) / 1e9 + self::REVOKE_IN_FLIGHT_SECONDS - self::REVOKE_IN_FLIGHT_MARGIN;
			$deadline = $deadline === null ? $announced : min($deadline, $announced);
		}

		return $this->protocolClient->revokeGrant($key, $userId, $deadline);
	}

	private function deleteLegacySession(DocumentSession $session): void
	{
		if (!$session->delete())
		{
			DocumentSessionTable::deactivateByIds([(int)$session->getId()]);
		}
	}

	/**
	 * Tells whether the grant a legacy session waits the revoke of has been given again to the same user for the same
	 * key: the platform keeps one grant per key and user, so the repeated revoke would end a view opened again with
	 * the right. The grant counts as given again once the platform has taken the open of an active session of the
	 * pair, as the registry of the opens tells it; an open the platform has not answered yet only puts the revoke
	 * off, for {@see self::REOPENING_WINDOW} at most, and an open which never reached the platform gives nothing
	 * away, so the revoke goes on. The pair is legacy only while the key is: the shared scheme grants its own
	 * subjects.
	 *
	 * @return string|null self::REOPENING_GRANTED, self::REOPENING_IN_FLIGHT or null for none
	 */
	private function findReopening(DocumentSession $pending): ?string
	{
		if (isset(DocumentSessionManager::extractVoMetadata($pending)['viewKey']))
		{
			return null;
		}
		$key = HostDocumentKey::resolve($pending);
		$state = (new DocumentStateRepository())->getByKey($key);
		if ($state && SharedSessionScope::version($state) !== 0)
		{
			return null;
		}

		$subject = $this->legacyGrantSubject($pending);
		$sessionIds = [];
		$rows = DocumentSessionTable::query()
			->setSelect(['*'])
			->where('OBJECT_ID', (int)$pending->getObjectId())
			->where('USER_ID', (int)$pending->getUserId())
			->where('SERVICE', DocumentService::Vibeoffice->value)
			->where('STATUS', DocumentSession::STATUS_ACTIVE)
			->whereNot('ID', (int)$pending->getId())
			->fetchAll()
		;
		foreach ($rows as $row)
		{
			$candidate = DocumentSession::buildFromArray($row);
			if (HostDocumentKey::resolve($candidate) === $key && $this->legacyGrantSubject($candidate) === $subject)
			{
				$sessionIds[] = (int)$row['ID'];
			}
		}
		if ($sessionIds === [])
		{
			return null;
		}

		$opens = PlatformSessionTable::query()
			->setSelect(['STATUS', 'API_SESSION_ID', 'CREATE_TIME'])
			->where('HOST_DOC_KEY', $key)
			->whereIn('DOCUMENT_SESSION_ID', $sessionIds)
			->fetchAll()
		;
		$reopening = null;
		$inFlightSince = time() - self::REOPENING_WINDOW;
		foreach ($opens as $open)
		{
			if ($open['STATUS'] === PlatformSessionTable::STATUS_ACTIVE && $open['API_SESSION_ID'] !== null)
			{
				return self::REOPENING_GRANTED;
			}
			$createdAt = $open['CREATE_TIME'] instanceof \Bitrix\Main\Type\DateTime
				? $open['CREATE_TIME']->getTimestamp()
				: 0
			;
			if ($open['STATUS'] === PlatformSessionTable::STATUS_PENDING && $createdAt >= $inFlightSince)
			{
				$reopening = self::REOPENING_IN_FLIGHT;
			}
		}

		return $reopening;
	}

	/**
	 * Tells whether a concurrent pass has already left the session waiting for its revoke: the update of a status to
	 * the same value changes no row on MySQL.
	 */
	private function isLeftWaiting(DocumentSession $session): bool
	{
		$row = DocumentSessionTable::query()
			->setSelect(['STATUS'])
			->where('ID', (int)$session->getId())
			->fetch()
		;

		return $row && in_array((int)$row['STATUS'], DocumentSessionTable::DROP_PENDING_STATUSES, true);
	}

	public function terminateSessionsByExternalLink(int $externalLinkId): void
	{
		if ((!$this->object instanceof File && !$this->object instanceof Folder) || $externalLinkId <= 0)
		{
			return;
		}
		$repository = new DocumentStateRepository();
		$objectId = (int)$this->object->getRealObjectId();
		$isFolder = $this->object instanceof Folder;
		$marked = $repository->withPrimaryTransaction(function () use ($repository, $objectId, $externalLinkId, $isFolder): Result {
			DocumentStateRepository::fetchForUpdate(ObjectTable::query()->setSelect(['ID'])->where('ID', $objectId));

			return (new AccessRevocation($repository, $this->protocolClient))
				->markExternalSourceLocked($objectId, $externalLinkId, $isFolder)
			;
		});
		if (!$marked->isSuccess())
		{
			return;
		}
		$this->processMarked($marked, $repository);
		$legacy = [];
		$filter = [
			'=SERVICE' => DocumentService::Vibeoffice->value,
			'=EXTERNAL_LINK_ID' => $externalLinkId,
			'=STATUS' => DocumentSession::STATUS_ACTIVE,
		];
		if (!$isFolder)
		{
			$filter['=OBJECT_ID'] = $objectId;
		}
		foreach (DocumentSession::getModelList(['filter' => $filter]) as $session)
		{
			if ($isFolder && !ObjectTable::query()->setSelect(['ID'])
				->where('REAL_OBJECT_ID', (int)$session->getObjectId())
				->where('TYPE', ObjectTable::TYPE_FILE)
				->where('PATH_CHILD.PARENT_ID', $objectId)
				->setLimit(1)->fetch())
			{
				continue;
			}
			$state = $repository->getByKey(HostDocumentKey::resolve($session));
			if (!$state || SharedSessionScope::version($state) === 0)
			{
				$legacy[] = $session;
			}
		}
		$this->revokeExternalGrants($legacy);
		$this->finishLocalSessions($legacy);
		$this->deleteLocalSessions($legacy);
	}

	/**
	 * @param bool $isLimited the time is asked before every binding: a marked binding the time did not reach is
	 *     left to the maintenance of the shared scheme, which repeats every pending revoke
	 */
	private function processMarked(Result $marked, DocumentStateRepository $repository, bool $isLimited = false): void
	{
		if ($marked->isSuccess())
		{
			$revocation = new AccessRevocation($repository, $this->protocolClient);
			foreach ($marked->getData()['registryIds'] as $id)
			{
				if ($isLimited && !$this->mayStartRequest())
				{
					return;
				}
				$revocation->processBinding($id, $isLimited ? $this->getMonotonicDropDeadline() : null);
			}
		}
	}

	/** @param DocumentSession[] $localSessions */
	private function finishLocalSessions(array $localSessions): void
	{
		$sessionIds = [];
		foreach ($localSessions as $session)
		{
			$sessionIds[] = (int)$session->getId();
		}

		// The same chunking the finalizer applies to its session ids.
		foreach (array_chunk($sessionIds, 300) as $chunk)
		{
			DocumentSessionTable::deactivateByIds($chunk);
		}
	}

	/**
	 * @param DocumentSession[] $localSessions
	 */
	private function revokeExternalGrants(array $localSessions): void
	{
		foreach ($localSessions as $session)
		{
			// Idempotent: the platform returns 204 even without an active grant.
			$this->protocolClient->revokeGrant(
				HostDocumentKey::resolve($session),
				$this->legacyGrantSubject($session),
			);
		}
	}

	/**
	 * @param DocumentSession[] $localSessions
	 */
	private function deleteLocalSessions(array $localSessions): void
	{
		foreach ($localSessions as $session)
		{
			$session->delete();
		}
	}

	/**
	 * @return DocumentSession[]
	 */
	private function getSessionsToTerminate(): array
	{
		$sessionsToDelete = [];
		if (!$this->object instanceof File)
		{
			return $sessionsToDelete;
		}

		$supportsUnifiedLink = $this->object->supportsUnifiedLink();
		$unifiedLinkAccessService = null;
		if ($supportsUnifiedLink)
		{
			$unifiedLinkAccessService = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
		}

		$sessions = $this->findOpenSessions();

		foreach ($sessions as $session)
		{
			// it was ended by an earlier revoke, whatever the rights are now: only the revoke of its grant is left
			if ($session->isDropPending())
			{
				$sessionsToDelete[] = $session;

				continue;
			}
			$state = (new DocumentStateRepository())->getByKey(HostDocumentKey::resolve($session));
			if ($state && SharedSessionScope::version($state) !== 0)
			{
				if (SharedSessionScope::version($state) === 1 && !$this->hasSharedSourceAccess($session))
				{
					$sessionsToDelete[] = $session;
				}

				continue;
			}
			$sessionUserId = $session->getUserId();
			$securityContext = $this->object->getStorage()?->getSecurityContext($sessionUserId);
			if ($securityContext === null)
			{
				continue;
			}

			$unifiedLinkAccessLevel = UnifiedLinkAccessLevel::Denied;
			if ($supportsUnifiedLink && $unifiedLinkAccessService !== null)
			{
				$attachedObject = $session->getContext()?->getAttachedObject();
				$unifiedLinkAccessLevel = $unifiedLinkAccessService->check($this->object, $attachedObject, $sessionUserId);
			}

			$typeAndRightsNotMatch = false;

			if ($session->isView())
			{
				$canRead = $session->canRead($securityContext);
				$canReadByLink = $unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Read->value;

				$typeAndRightsNotMatch = !($canRead || $canReadByLink);
			}

			if ($session->isEdit())
			{
				$canEdit = $session->canEdit($securityContext);
				$canEditByLink = $unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Edit->value;

				$typeAndRightsNotMatch = !($canEdit || $canEditByLink);
			}

			if ($typeAndRightsNotMatch)
			{
				$sessionsToDelete[] = $session;
			}
		}

		return $sessionsToDelete;
	}

	private function hasSharedSourceAccess(DocumentSession $session): bool
	{
		$rows = PlatformSessionTable::query()->setSelect(SharedEditingSchema::sessionFields())
			->where('HOST_DOC_KEY', HostDocumentKey::resolve($session))
			->where('DOCUMENT_SESSION_ID', (int)$session->getId())->fetchAll()
		;
		foreach ($rows as $row)
		{
			if ($session->isView())
			{
				return SharedSessionScope::matchesViewBinding($session, $row)
					&& \Bitrix\Disk\Document\Vibeoffice\Open\EntryAdmission::canRetainView($session, $row);
			}
			if (!SharedSessionScope::matchesBinding($session, $row))
			{
				continue;
			}
			if ((int)$row['ACCESS_REVOKE_STATE'] !== 0
				|| ($row['ACCESS_EXPIRES_AT'] !== null && $row['ACCESS_EXPIRES_AT']->getTimestamp() <= time()))
			{
				return false;
			}
			$actor = (int)$row['ACTOR_USER_ID'];
			// A non-employee has no actor: the user of the document session is checked, as in OnlyOffice.
			$sessionUser = $actor > 0 ? $actor : (int)$session->getUserId();
			$access = SharedSessionScope::access($row);
			$confirmations = $access['context']['confirmationFingerprints'] ?? [];
			$seedObjectIds = array_filter([
				(int)$this->object->getId(),
				(int)$this->object->getRealObjectId(),
				(int)$session->getObjectId(),
			]);
			$seedExternalLinkIds = in_array($row['ACCESS_SOURCE_TYPE'], ['external', 'unified'], true)
				? [(int)$row['ACCESS_SOURCE_ID']]
				: [];
			$seedAttachedIds = $row['ACCESS_SOURCE_TYPE'] === 'attached' ? [(int)$row['ACCESS_SOURCE_ID']] : [];
			$includeObjectPaths = $row['ACCESS_SOURCE_TYPE'] !== 'external' || array_key_exists('classicLink', $confirmations);

			return DocumentStateRepository::withPreLockedObjects(
				$seedObjectIds,
				$seedExternalLinkIds,
				[],
				$seedAttachedIds,
				$includeObjectPaths,
				function () use ($row, $actor, $sessionUser, $access, $confirmations): bool {
					if (in_array($row['ACCESS_SOURCE_TYPE'], ['external', 'unified'], true))
					{
						$link = ExternalLink::loadById((int)$row['ACCESS_SOURCE_ID']);
						$revisions = AccessRevocation::sourceRevisions([(int)$row['ACCESS_SOURCE_ID']]);
						$isGuest = $actor <= 0 || (UserTable::getById($actor)->fetch()['EXTERNAL_AUTH_ID'] ?? null)
							=== DocumentEditorUser::EXTERNAL_AUTH_ID;
						$linkValid = $link && $this->object instanceof File
							&& DocumentStateRepository::externalLinkMatchesFile($link, $this->object)
							&& !$link->isSpecificVersion()
							&& AccessRevocation::hasCurrentSourceRevision($row, $revisions[(int)$row['ACCESS_SOURCE_ID']] ?? null)
							&& ($row['ACCESS_SOURCE_TYPE'] === 'unified' && !$isGuest
								? (new SharedEditingAccess())->hasShortLinkEditAccess(
									$this->object,
									(int)$row['ACCESS_SOURCE_ID'],
									$actor,
									array_key_exists('unifiedLink', $confirmations) ? 'internal-unified' : 'native',
								)
								: $link->getAccessRight() === ExternalLink::ACCESS_RIGHT_EDIT)
							&& ($link->getDeathTime() === null || $link->getDeathTime()->getTimestamp() > time());
						if (!$linkValid)
						{
							return false;
						}
						if (!array_key_exists('unifiedLink', $confirmations))
						{
							return true;
						}
					}
					if (array_key_exists('unifiedLink', $confirmations))
					{
						return SharedEditingAccess::allowsUnifiedLinkConfirmation($row['ACCESS_SOURCE_TYPE'])
							&& $sessionUser > 0
							&& ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class)
								->checkFreshUnifiedLinkSource($this->object, $sessionUser)->canEdit()
							&& $confirmations['unifiedLink'] === UnifiedLinkSourceRevision::fingerprint(
								$this->object, DocumentStateRepository::hasOpenTransaction());
					}
					$type = $row['ACCESS_SOURCE_TYPE'];
					$attachedId = $access['context']['attachedObjectId'] ?? null;
					if (($type === 'internal' && ($attachedId !== null || (int)$row['ACCESS_SOURCE_ID'] !== 0))
						|| ($type === 'attached' && (!is_int($attachedId) || $attachedId <= 0
							|| $attachedId !== (int)$row['ACCESS_SOURCE_ID']))
						|| !in_array($type, ['internal', 'attached'], true))
					{
						return false;
					}

					return (new SharedEditingAccess())->hasNativeEditAccess($this->object,
						new DocumentSessionContext((int)$this->object->getRealObjectId(), $attachedId), $sessionUser);
				},
			);
		}

		return false;
	}
}
