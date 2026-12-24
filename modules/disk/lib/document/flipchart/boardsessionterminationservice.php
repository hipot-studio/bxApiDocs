<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Flipchart;

use Bitrix\Disk\AttachedObject;
use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\BoundedSessionTerminationService;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionContext;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Main\DI\ServiceLocator;

/**
 * Ends the sessions of a board, of its versions included, by kicking their users off the board service.
 *
 * A termination which repeats itself ({@see keepSessionsOnFailedDrop()}) marks the sessions as waiting for their
 * kick before it asks for it, {@see DocumentSession::STATUS_DROP_PENDING} after a revoke of rights and
 * {@see DocumentSession::STATUS_DROP_PENDING_KEEPS_SAVE} in the trash, and makes them inactive only once the board
 * service has taken the kick: a kick it did not take is asked for again by the next pass, whatever the rights are by
 * then. Without it the sessions are made inactive before the kick, whatever its answer, as before.
 *
 * The sessions of the board itself and those of every version of it are kicked apart, since a version is a document
 * of its own for the board service, and in each of them the users apart from the guests, whose kick takes two
 * requests: a taken part is ended at once. The active ones go first, those waiting for a repeated kick last, the
 * ones tried longer ago behind: a kick which fails, or runs out of the time, every pass does not keep the others
 * waiting (Bitrix24 task 798625). The kick goes by the user, so a waiting session of a user who has opened the
 * board again with an allowed access is ended without it.
 */
class BoardSessionTerminationService implements BoundedSessionTerminationService
{
	private bool $keepsSessionsOnFailedDrop = false;
	private ?\Closure $mayStartDrop = null;
	private bool $hasSessionsLeftOpen = false;
	private bool $wasInterrupted = false;

	/**
	 * @param BaseObject $object
	 */
	public function __construct(
		private readonly BaseObject $object,
	)
	{
	}

	public function terminateSessionsWithInsufficientRights(): void
	{
		$this->resetState();
		if (!$this->object instanceof File)
		{
			return;
		}

		// a session waiting for its kick was ended by an earlier revoke: only the kick is left to do
		$waiting = $this->createSessionManager($this->object)
			->findSessionsOfAllVersions(DocumentSessionTable::DROP_PENDING_STATUSES)
		;
		// one selection for both: a session opened meanwhile, its rights not checked, does not spare anyone
		[$unallowed, $allowedUsers] = $this->splitByRights(
			$this->object,
			$this->createSessionManager($this->object)->findSessionsOfAllVersions([DocumentSession::STATUS_ACTIVE]),
		);

		$this->terminateSessions([...$unallowed, ...$waiting], false, $allowedUsers);
	}

	public function terminateAllSessions(): void
	{
		$this->resetState();
		if (!$this->object instanceof File)
		{
			return;
		}

		$sessions = $this->createSessionManager($this->object)->findSessionsOfAllVersions([
			DocumentSession::STATUS_ACTIVE,
			...DocumentSessionTable::DROP_PENDING_STATUSES,
		]);

		$this->terminateSessions($sessions, true);
	}

	/**
	 * Keeps the sessions whose kick the board service did not take waiting for a repeated kick, for a caller which
	 * repeats the termination later.
	 */
	public function keepSessionsOnFailedDrop(): void
	{
		$this->keepsSessionsOnFailedDrop = true;
	}

	/**
	 * Asks before every kick whether there is still time for it, since a kick the service does not answer costs a
	 * network timeout.
	 *
	 * @param \Closure $mayStartDrop `fn(): bool`
	 * @param float|null $deadline not used: the time is asked before every request to the board service instead
	 */
	public function limitDropsBy(\Closure $mayStartDrop, ?float $deadline = null): void
	{
		$this->mayStartDrop = $mayStartDrop;
	}

	/**
	 * Tells whether the last termination stopped for the lack of time with active sessions not kicked yet: they are
	 * still active, so the next termination finds them again.
	 */
	public function wasInterrupted(): bool
	{
		return $this->wasInterrupted;
	}

	/**
	 * Tells whether the last termination left sessions waiting for their kick: the service did not take it, or the
	 * time did not reach them.
	 */
	public function hasSessionsLeftOpen(): bool
	{
		return $this->hasSessionsLeftOpen;
	}

	/**
	 * @param DocumentSession[] $sessions the active ones before those waiting for a repeated kick
	 * @param bool $isTrash the sessions are ended by the pass of the trash
	 * @param array<int, array<int, true>> $allowedUsers by version (0 for the board itself), the users with an
	 *   allowed active session: their waiting sessions are ended without a kick
	 */
	private function terminateSessions(array $sessions, bool $isTrash, array $allowedUsers = []): void
	{
		foreach ($this->groupForKicks($sessions) as [$versionId, $isWaiting, $group])
		{
			if ($isWaiting)
			{
				$group = $this->endWithoutKickForAllowedUsers($group, $allowedUsers[(int)$versionId] ?? []);
				if ($group === [])
				{
					continue;
				}
			}

			if ($this->mayStartDrop !== null && !($this->mayStartDrop)())
			{
				if ($isWaiting)
				{
					$this->hasSessionsLeftOpen = true;
				}
				else
				{
					$this->wasInterrupted = true;
				}

				return;
			}

			if (!$isWaiting)
			{
				$group = $this->markAsEnded($group, $isTrash);
				if ($group === [])
				{
					continue;
				}
			}

			$sessionIds = array_map(static fn (DocumentSession $session): int => (int)$session->getId(), $group);
			if ($this->kick($group, $versionId))
			{
				DocumentSessionTable::markNonActiveIfDropPending($sessionIds);

				continue;
			}

			// behind the others in the next round; the start of the session is kept for the deferred save
			DocumentSessionTable::markDropAttempted($sessionIds);
			$this->hasSessionsLeftOpen = true;
		}
	}

	/**
	 * @param DocumentSession[] $waiting
	 * @param array<int, true> $allowedUsers
	 * @return DocumentSession[] the sessions left to kick
	 */
	private function endWithoutKickForAllowedUsers(array $waiting, array $allowedUsers): array
	{
		$toKick = [];
		$toEnd = [];
		foreach ($waiting as $session)
		{
			$userId = (int)$session->getUserId();
			if ($userId > 0 && isset($allowedUsers[$userId]))
			{
				$toEnd[] = (int)$session->getId();
			}
			else
			{
				$toKick[] = $session;
			}
		}
		if ($toEnd !== [])
		{
			DocumentSessionTable::markNonActiveIfDropPending($toEnd);
		}

		return $toKick;
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @return DocumentSession[] the sessions this termination has ended: a session ended by another one meanwhile is
	 *   left to it
	 */
	private function markAsEnded(array $sessions, bool $isTrash): array
	{
		$ended = [];
		foreach ($sessions as $session)
		{
			$isEnded = $this->keepsSessionsOnFailedDrop
				? DocumentSessionTable::markDropPendingIfActive((int)$session->getId(), $isTrash)
				: $session->setAsNonActive()
			;
			if ($isEnded)
			{
				$ended[] = $session;
			}
		}

		return $ended;
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @return array<int, array{0: int|null, 1: bool, 2: DocumentSession[]}> the version, whether the sessions wait
	 *   for a repeated kick, the sessions, either of the users or of the guests; in the order of the sessions
	 */
	private function groupForKicks(array $sessions): array
	{
		$groups = [];
		foreach ($sessions as $session)
		{
			$versionId = (int)$session->getVersionId() > 0 ? (int)$session->getVersionId() : null;
			$isWaiting = $session->isDropPending();
			// the users and the guests are kicked by requests of their own, each in its own place of the queue
			$isGuest = $session->getUserId() < 0;
			$key = ($isWaiting ? 'waiting' : 'active') . ':' . (int)$versionId . ':' . ($isGuest ? 'guests' : 'users');
			$groups[$key] ??= [$versionId, $isWaiting, []];
			$groups[$key][2][] = $session;
		}

		return array_values($groups);
	}

	private function resetState(): void
	{
		$this->hasSessionsLeftOpen = false;
		$this->wasInterrupted = false;
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @param int|null $versionId the version of the board the sessions are of, null for the board itself
	 * @return bool false when the board service did not take the kick
	 */
	protected function kick(array $sessions, ?int $versionId): bool
	{
		return BoardService::kickUnallowedUsers($sessions, $this->object, $versionId, $this->mayStartDrop);
	}

	public function terminateSessionsByExternalLink(int $externalLinkId): void
	{
		if (!$this->object instanceof File)
		{
			return;
		}

		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::FlipChart->value,
				'=OBJECT_ID' => $this->object->getId(),
				'=EXTERNAL_LINK_ID' => $externalLinkId,
				'=STATUS' => DocumentSession::STATUS_ACTIVE,
			],
		]);

		if (empty($sessions))
		{
			return;
		}

		$this->markSessionAsNonActive($sessions);
		BoardService::kickUnallowedUsers($sessions, $this->object);
	}

	private function createSessionManager(File|AttachedObject $object): SessionManager
	{
		$manager = new SessionManager();
		if ($object instanceof File)
		{
			$manager->setFile($object);
			$sessionContext = new DocumentSessionContext(
				(int)$object->getId(),
				null,
				null,
			);
		}
		else
		{
			$manager->setFile($object->getFile());
			$sessionContext = new DocumentSessionContext(
				(int)$object->getFileId(),
				(int)$object->getId(),
				null,
			);
		}
		$manager->setSessionContext($sessionContext);

		return $manager;
	}

	public function findUnallowedSessions(File|AttachedObject $object): array
	{
		return $this->splitByRights(
			$object,
			$this->createSessionManager($object)->findSessionsOfAllVersions([DocumentSession::STATUS_ACTIVE]),
		)[0];
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @return array{0: DocumentSession[], 1: array<int, array<int, true>>} the sessions whose user may not have them
	 *   by now, and by version (0 for the board itself) the registered users with an allowed one
	 */
	private function splitByRights(File|AttachedObject $object, array $sessions): array
	{
		$unifiedLinkAccessService = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);

		$supportsUnifiedLink = $object instanceof File
			? $object->supportsUnifiedLink()
			: (bool)$object->getFile()?->supportsUnifiedLink()
		;
		$unallowed = [];
		$allowedUsers = [];

		foreach ($sessions as $session)
		{
			if ($session->getUserId() < 0)
			{
				continue;
			}

			$userId = $session->getUserId();
			if ($object instanceof File)
			{
				$context = $object->getStorage()?->getSecurityContext($session->getUserId());
				$canUpdate = $object->canUpdate($context);
				$canRead = $canUpdate || $object->canRead($context);

				$canUpdateByLink = false;
				$canReadByLink = false;

				if (!$canUpdate && $supportsUnifiedLink)
				{
					$attachedObject = $session->getContext()?->getAttachedObject();
					$unifiedLinkAccessLevel = $unifiedLinkAccessService->check($object, $attachedObject, $userId);
					$canUpdateByLink = $unifiedLinkAccessLevel === UnifiedLinkAccessLevel::Edit;
					$canReadByLink = $canUpdateByLink || $unifiedLinkAccessLevel === UnifiedLinkAccessLevel::Read;
				}
			}
			else
			{
				/** @var AttachedObject $object */
				$canUpdate = $object->canUpdate($userId);
				$canRead = $canUpdate || $object->canRead($userId);
				$canUpdateByLink = false;
				$canReadByLink = false;

				if (!$canUpdate && $supportsUnifiedLink)
				{
					$unifiedLinkAccessLevel = $unifiedLinkAccessService->check($object->getFile(), $object, $userId);
					$canUpdateByLink = $unifiedLinkAccessLevel === UnifiedLinkAccessLevel::Edit;
					$canReadByLink = $canUpdateByLink || $unifiedLinkAccessLevel === UnifiedLinkAccessLevel::Read;
				}
			}

			if (
				(
					$session->isEdit()
					&& !$canUpdate
					&& !$canUpdateByLink
				)
				|| (
					$session->isView()
					&& !$canRead
					&& !$canReadByLink
				)
			)
			{
				$unallowed[] = $session;
			}
			elseif ($userId > 0)
			{
				$allowedUsers[(int)$session->getVersionId()][$userId] = true;
			}
		}

		return [$unallowed, $allowedUsers];
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @return void
	 */
	private function markSessionAsNonActive(array $sessions): void
	{
		foreach ($sessions as $session)
		{
			$session->setAsNonActive();
		}
	}
}
