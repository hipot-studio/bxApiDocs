<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\OnlyOffice\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\Models\GuestUser;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientFactory;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientInterface;
use Bitrix\Disk\Document\BoundedSessionTerminationService;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\RevokedOnKeyCheck;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\TerminatedSessionCleaner;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Internals\ObjectPathTable;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Main\Application;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Result;
use Psr\Container\NotFoundExceptionInterface;

class OnlyOfficeSessionTerminationService implements BoundedSessionTerminationService
{
	private readonly CommandServiceClientInterface $commandServiceClient;
	private bool $hasSessionsLeftOpen = false;
	private bool $keepsSessionsOnFailedDrop = false;
	private ?\Closure $mayStartDrop = null;
	private bool $wasInterrupted = false;
	/** The end of the time of the pass, see limitDropsBy(). */
	private ?float $deadline = null;
	/**
	 * The sessions the pass of the trash left waiting for their drop on a file back from the trash whose people
	 * still have the right, by id: a revoke of rights repeats their drops with the save kept.
	 * @var array<int, true>
	 */
	private array $dropPendingWithTheRight = [];
	private ?bool $supportsUnifiedLink = null;

	/**
	 * @param BaseObject $object
	 * @throws ConfigurationException
	 * @throws ObjectNotFoundException
	 * @throws NotFoundExceptionInterface
	 */
	public function __construct(
		private readonly BaseObject $object,
	)
	{
		$this->commandServiceClient = CommandServiceClientFactory::createCommandServiceClient();
	}

	public function terminateSessionsWithInsufficientRights(): void
	{
		$this->terminateSessions($this->getSessionsToTerminate());
	}

	/**
	 * Drops every session of the file, the ones to repeat the drop of included, whatever the rights are. An editing
	 * session goes to terminated as in {@see terminateSessionsWithInsufficientRights()}, so the final save of the
	 * editor server still finds it by the key. Its editor keeps the right to save: a session whose drop the server
	 * did not take waits for it as {@see DocumentSession::STATUS_DROP_PENDING_KEEPS_SAVE}, and once the repeated drop
	 * is taken it goes back to terminated, not away with the terminated sessions of its key. A session which waits
	 * for its drop after a revoke of rights goes as before.
	 */
	public function terminateAllSessions(): void
	{
		$this->terminateSessions($this->getAllSessions(), keepsFinalSave: true);
	}

	/**
	 * Ends the editing of the file as {@see terminateAllSessions()} does, the viewing left alone: a viewer of a file
	 * in the trash can keeps the view, and the views opened before the deletion were ended by it. A viewing session
	 * waiting for its drop is left to the termination which put it there.
	 */
	public function terminateAllEditSessions(): void
	{
		$sessions = array_filter(
			$this->getAllSessions(),
			static fn(DocumentSession $session): bool => $session->isEdit(),
		);

		$this->terminateSessions(array_values($sessions), keepsFinalSave: true);
	}

	public function terminateSessionsByExternalLink(int $externalLinkId): void
	{
		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'=OBJECT_ID' => $this->object->getId(),
				'=EXTERNAL_LINK_ID' => $externalLinkId,
			],
		]);

		$this->terminateSessions($sessions, revokesLink: true);
	}

	/**
	 * Keeps the record of a session whose drop the document server did not take for a caller which repeats the
	 * termination later. Without it an editing session stays terminated, as after a drop taken; a viewing session
	 * is deleted.
	 *
	 * An editing session is marked {@see DocumentSession::STATUS_TERMINATED} first, and then, once its drop has
	 * failed, {@see DocumentSession::STATUS_DROP_PENDING}, which the save callback, the download of the document and
	 * the actions of its user do not take, so the key accepts no save of that user. Only the next termination finds
	 * it, to drop it again. A viewing session goes straight to STATUS_DROP_PENDING after its drop fails.
	 */
	public function keepSessionsOnFailedDrop(): void
	{
		$this->keepsSessionsOnFailedDrop = true;
	}

	/**
	 * Asks before every drop whether there is still time for it, since a drop the server does not answer costs a
	 * network timeout. The sessions of users who have lost their right come first; when the time runs out on them,
	 * the termination stops and tells so, see {@see wasInterrupted()}: they are still active, so a next termination
	 * finds them by the same check of the rights. Sessions which wait for a repeated drop come last, as a queue in
	 * which a drop failed again goes to the end, and those the time did not reach count as left open: a later round
	 * tries them before the ones which have just failed, so one drop failing for the whole time keeps none away.
	 *
	 * @param \Closure $mayStartDrop `fn(): bool`
	 * @param float|null $deadline bounds the waits for the lock of the file of a record brought back after a failed
	 *     drop, see DocumentSession::restoreAsDropPending(); a drop itself is bounded by the timeouts of its client
	 */
	public function limitDropsBy(\Closure $mayStartDrop, ?float $deadline = null): void
	{
		$this->mayStartDrop = $mayStartDrop;
		$this->deadline = $deadline;
	}

	/**
	 * Tells whether the last termination stopped for the lack of time with sessions to end not gone over yet.
	 */
	public function wasInterrupted(): bool
	{
		return $this->wasInterrupted;
	}

	/**
	 * Tells whether the last termination left sessions open because the document server did not take a drop.
	 */
	public function hasSessionsLeftOpen(): bool
	{
		return $this->hasSessionsLeftOpen;
	}

	/**
	 * @param DocumentSession[] $sessions
	 * @param bool $revokesLink an explicit revoke of a public link takes the save away from its sessions even in
	 *   the trash
	 */
	private function terminateSessions(array $sessions, bool $keepsFinalSave = false, bool $revokesLink = false): void
	{
		$this->hasSessionsLeftOpen = false;
		$this->wasInterrupted = false;

		foreach ($sessions as $session)
		{
			if ($this->mayStartDrop !== null && !($this->mayStartDrop)())
			{
				if ($session->isDropPending())
				{
					$this->hasSessionsLeftOpen = true;
				}
				else
				{
					$this->wasInterrupted = true;
				}

				break;
			}

			// The wait of the trash keeps the save while the file is in the trash, unless its public link is revoked,
			// and after the restore while its person keeps the right. Otherwise the termination takes it for its own,
			// so the key is closed to the save as by any revoke.
			$keepsSave = $session->isDropPendingKeepingSave()
				&& (
					$keepsFinalSave
					|| (
						!$revokesLink
						&& ($this->object->isDeleted() || isset($this->dropPendingWithTheRight[(int)$session->getId()]))
					)
				)
			;
			if ($session->isDropPendingKeepingSave() && !$keepsSave)
			{
				$session->setAsDropPendingAfterRevoke();
			}

			if (!$session->isEdit())
			{
				$this->terminateAsBefore($session, $keepsFinalSave);

				continue;
			}

			if ($session->isDropPending())
			{
				$this->repeatDrop($session, $keepsSave);

				continue;
			}

			// A connect or a callback coming while the drop is on its way has to see the terminated session already.
			// A session ended by another termination meanwhile keeps its status whatever this drop gives.
			$isTerminatedHere = $session->setAsTerminated();

			$dropResult = $this->drop($session);
			// no final callback comes for a key the server does not hold: the record of an editor who keeps the
			// right to save goes, the one of a revoked editor stays to refuse him the key
			if (
				$keepsFinalSave
				&& $isTerminatedHere
				&& $this->isDocumentKeyNotFound($dropResult)
				&& $this->removesRecordOfGoneKey($session)
			)
			{
				continue;
			}
			if ($dropResult->isSuccess() || $this->isDocumentKeyNotFound($dropResult))
			{
				// the final callback of the editor server comes after the drop and finds the session by its key
				continue;
			}

			$this->hasSessionsLeftOpen = true;
			if (!$isTerminatedHere || !$this->keepsSessionsOnFailedDrop)
			{
				continue;
			}

			if ($session->setAsDropPending($keepsFinalSave))
			{
				continue;
			}
			// a final callback of the key may have taken the terminated record away while the drop was on its way
			if ($session->restoreAsDropPending($keepsFinalSave, $this->deadline))
			{
				continue;
			}
			// a record which could not be marked waiting for a repeated drop is not kept, as before the repeats
			$session->delete();
		}
	}

	private function terminateAsBefore(DocumentSession $session, bool $keepsFinalSave): void
	{
		$dropResult = $this->drop($session);
		if ($dropResult->isSuccess() || $this->isDocumentKeyNotFound($dropResult))
		{
			$session->delete();

			return;
		}

		$this->hasSessionsLeftOpen = true;
		if ($this->keepsSessionsOnFailedDrop)
		{
			if ($session->isDropPending())
			{
				DocumentSessionTable::postponeDropPending((int)$session->getId());

				return;
			}

			if ($session->setAsDropPendingUnlessEnded($keepsFinalSave))
			{
				return;
			}
		}

		$session->delete();
	}

	/**
	 * The session waits for a repeated drop. Once the server has taken it, the session goes together with the
	 * terminated sessions of its key: no final callback is bound to the key any more. A session the pass of the
	 * trash ended, whose editor may still save, is terminated instead, so that the final callback after the drop
	 * finds it; with the key gone from the server no callback comes, and the session goes unless its person is
	 * revoked.
	 *
	 * @param bool $keepsSave the session keeps the save, see terminateSessions()
	 */
	private function repeatDrop(DocumentSession $session, bool $keepsSave): void
	{
		$dropResult = $this->drop($session);
		if ($dropResult->isSuccess() || $this->isDocumentKeyNotFound($dropResult))
		{
			// the server holds no document under the key: no final callback comes, see terminateSessions()
			if (
				$keepsSave
				&& $this->isDocumentKeyNotFound($dropResult)
				&& $this->removesRecordOfGoneKey($session)
			)
			{
				return;
			}

			if ($keepsSave)
			{
				DocumentSessionTable::markTerminatedIfDropPending((int)$session->getId());

				return;
			}

			$terminatedSessions = DocumentSession::getModelList([
				'filter' => [
					'=SERVICE' => DocumentService::OnlyOffice->value,
					'=EXTERNAL_HASH' => $session->getExternalHash(),
					'=STATUS' => DocumentSession::STATUS_TERMINATED,
				],
			]);
			foreach ($terminatedSessions as $terminatedSession)
			{
				$terminatedSession->delete();
			}
			$session->delete();

			return;
		}

		$this->hasSessionsLeftOpen = true;
		if ($this->keepsSessionsOnFailedDrop)
		{
			// to the end of the queue, so that the next round tries the others before this one again
			DocumentSessionTable::postponeDropPending((int)$session->getId());
		}
	}

	/**
	 * A failed check of the right keeps the record and lets the pass go on as before the cleanup: a terminated
	 * record lingers, which is no harm, while one broken attachment must not stop the drop of the others.
	 *
	 * @return bool true when the record went
	 */
	private function removesRecordOfGoneKey(DocumentSession $session): bool
	{
		try
		{
			return (new TerminatedSessionCleaner(ServiceLocator::getInstance()->get(RevokedOnKeyCheck::class)))
				->removeUnlessRevoked($session)
			;
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);

			return false;
		}
	}

	private function drop(DocumentSession $session): Result
	{
		return $this->commandServiceClient->drop(
			$session->getExternalHash(),
			[(string)$session->getUserId()],
		);
	}

	/**
	 * The server holds no document under the key, so the session is closed already.
	 */
	private function isDocumentKeyNotFound(Result $dropResult): bool
	{
		foreach ($dropResult->getErrors() as $error)
		{
			if ($error->getCode() === CommandServiceClientInterface::ERROR_DOCUMENT_KEY_NOT_FOUND)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A drop ends every editor of a person on the key, so a person is kept while one of his active editing sessions
	 * on it lets him edit - one of the portal and one of a public link, say. A guest shares the user id with every
	 * other guest and is judged by his session alone.
	 *
	 * @param DocumentSession[] $sessions
	 * @return array<string, true> the editors who may edit, see self::getEditorKey()
	 */
	private function findEditorsWithTheRight(array $sessions, RevokedOnKeyCheck $revokedOnKeyCheck): array
	{
		$editors = [];
		foreach ($sessions as $session)
		{
			if (!$session->isEdit() || $session->isDropPending())
			{
				continue;
			}

			$key = $this->getEditorKey($session);
			if (!isset($editors[$key]) && $revokedOnKeyCheck->canEditNow($session))
			{
				$editors[$key] = true;
			}
		}

		return $editors + $this->findEditorsWithTheRightByInactiveSessions($sessions, $editors, $revokedOnKeyCheck);
	}

	/**
	 * An inactive session of the person on the key keeps him as well: the callback of a connect judges him by it,
	 * and may have made another session of his active by it. They are read only for the people about to be dropped.
	 *
	 * @param DocumentSession[] $sessions
	 * @param array<string, true> $editors the editors kept already
	 * @return array<string, true>
	 */
	private function findEditorsWithTheRightByInactiveSessions(
		array $sessions,
		array $editors,
		RevokedOnKeyCheck $revokedOnKeyCheck,
	): array
	{
		$hashes = [];
		$userIds = [];
		$pairs = [];
		foreach ($sessions as $session)
		{
			if (
				!$session->isEdit()
				|| $session->isDropPending()
				|| GuestUser::isGuestUserId($session->getUserId())
				|| isset($editors[$this->getEditorKey($session)])
			)
			{
				continue;
			}
			$hashes[$session->getExternalHash()] = $session->getExternalHash();
			$userIds[$session->getUserId()] = $session->getUserId();
			$pairs[$this->getEditorKey($session)] = true;
		}
		if ($hashes === [])
		{
			return [];
		}

		$found = [];
		$inactiveSessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'=OBJECT_ID' => $this->object->getId(),
				'@EXTERNAL_HASH' => array_values($hashes),
				'@USER_ID' => array_values($userIds),
				'=TYPE' => DocumentSession::TYPE_EDIT,
				'=STATUS' => DocumentSession::STATUS_NON_ACTIVE,
			],
		]);
		foreach ($inactiveSessions as $session)
		{
			// the query reads keys and people at once: a row of a pair nobody is to be dropped by is not judged
			$key = $this->getEditorKey($session);
			if (!isset($pairs[$key]) || isset($found[$key]))
			{
				continue;
			}
			if ($revokedOnKeyCheck->canEditNow($session))
			{
				$found[$key] = true;
			}
		}

		return $found;
	}

	private function getEditorKey(DocumentSession $session): string
	{
		$person = GuestUser::isGuestUserId($session->getUserId())
			? 'session:' . $session->getId()
			: 'user:' . $session->getUserId()
		;

		return $session->getExternalHash() . '|' . $person;
	}

	/**
	 * A document opened by a public link is read by it, whatever the rights are, while the link lives and still
	 * reaches the document: the link of a folder does not reach a file moved out of the folder or put in the trash.
	 * The document may be opened through a shortcut of it, and the session of the shortcut is reused when the original
	 * is opened by the same link: the link reaches the document if it reaches the original or that shortcut.
	 */
	private function canReadByExternalLink(DocumentSession $session, array &$readableByLink): bool
	{
		$context = $session->getContext();
		$externalLinkId = (int)$context?->getExternalLinkId();
		if ($externalLinkId <= 0)
		{
			return false;
		}

		$realObjectId = (int)$this->object->getRealObjectId();
		$openedObjectId = $context->getObjectId() > 0 ? $context->getObjectId() : $realObjectId;
		// the viewers of one link are many, the link is one: it is judged once a pass
		$key = $externalLinkId . ':' . $openedObjectId;
		if (!isset($readableByLink[$key]))
		{
			$externalLink = $context->getExternalLink();
			$readableByLink[$key] = $externalLink !== null
				&& !$externalLink->isExpired()
				&& $this->isReachedBy((int)$externalLink->getObjectId(), array_unique([$realObjectId, $openedObjectId]))
			;
		}

		return $readableByLink[$key];
	}

	/**
	 * The context is not trusted to name another object: only the document and its shortcuts count. The trash keeps
	 * the paths of what it holds, so an object in the trash, or in a folder in the trash, is reached by nothing; the
	 * trash is read with the path, as it is now: the document may have gone to it since it was loaded.
	 *
	 * @param int[] $objectIds
	 */
	private function isReachedBy(int $linkObjectId, array $objectIds): bool
	{
		$object = new Reference('REACHED', ObjectTable::class, Join::on('this.OBJECT_ID', 'ref.ID'));
		$object->configureJoinType(Join::TYPE_INNER);

		$row = ObjectPathTable::query()
			->registerRuntimeField($object)
			->setSelect(['OBJECT_ID'])
			->whereIn('OBJECT_ID', $objectIds)
			->where('PARENT_ID', $linkObjectId)
			->where('REACHED.REAL_OBJECT_ID', (int)$this->object->getRealObjectId())
			->where('REACHED.DELETED_TYPE', ObjectTable::DELETED_TYPE_NONE)
			->setLimit(1)
			->fetch()
		;

		return is_array($row);
	}

	/**
	 * @return DocumentSession[]
	 */
	private function getAllSessions(): array
	{
		if (!$this->object instanceof File)
		{
			return [];
		}

		return $this->findOpenSessions();
	}

	/**
	 * @return DocumentSession[]
	 */
	private function findOpenSessions(): array
	{
		return DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'OBJECT_ID' => $this->object->getId(),
				'@STATUS' => [DocumentSession::STATUS_ACTIVE, ...DocumentSessionTable::DROP_PENDING_STATUSES],
			],
			// the sessions still active first: a termination short of time ends them before the repeated drops,
			// which go as a queue, see DocumentSessionTable::postponeDropPending()
			'order' => ['STATUS' => 'ASC', 'CREATE_TIME' => 'ASC', 'ID' => 'ASC'],
		]);
	}

	private function getSessionsToTerminate(): array
	{
		$sessionsToDelete = [];
		$this->dropPendingWithTheRight = [];
		$this->supportsUnifiedLink = null;
		if (!$this->object instanceof File)
		{
			return $sessionsToDelete;
		}

		$sessions = $this->findOpenSessions();

		$revokedOnKeyCheck = ServiceLocator::getInstance()->get(RevokedOnKeyCheck::class);
		$editorsWithTheRight = $this->findEditorsWithTheRight($sessions, $revokedOnKeyCheck);
		$readableByLink = [];
		foreach ($sessions as $session)
		{
			// it was ended by an earlier revoke, whatever the rights are now: only its drop is left to do; the wait of
			// the trash on a restored file keeps the save of a person who has the right, see terminateSessions()
			if ($session->isDropPending())
			{
				$sessionsToDelete[] = $session;
				if (
					$session->isDropPendingKeepingSave()
					&& !$this->object->isDeleted()
					&& $this->keepsTheRight($session, $editorsWithTheRight, $revokedOnKeyCheck, $readableByLink)
				)
				{
					$this->dropPendingWithTheRight[(int)$session->getId()] = true;
				}

				continue;
			}

			if ($session->isEdit())
			{
				if (!isset($editorsWithTheRight[$this->getEditorKey($session)]))
				{
					$sessionsToDelete[] = $session;
				}

				continue;
			}

			if ($session->isView() && !$this->canStillRead($session, $readableByLink))
			{
				$sessionsToDelete[] = $session;
			}
		}

		return $sessionsToDelete;
	}

	/**
	 * Whether the person of a session waiting for its drop may still do what the session was opened for, by the same
	 * check a live session of his is judged by: a drop ends every editor of his on the key.
	 *
	 * @param array<string, true> $editorsWithTheRight see self::findEditorsWithTheRight()
	 */
	private function keepsTheRight(
		DocumentSession $session,
		array $editorsWithTheRight,
		RevokedOnKeyCheck $revokedOnKeyCheck,
		array &$readableByLink,
	): bool
	{
		if ($session->isEdit())
		{
			return isset($editorsWithTheRight[$this->getEditorKey($session)])
				|| !$revokedOnKeyCheck->isRevoked([$session])
			;
		}

		return $session->isView() && $this->canStillRead($session, $readableByLink);
	}

	/**
	 * A viewer reads the document by the rights, the unified link or the public link of his session. A person the
	 * storage gives no security context to is never taken for one without the right.
	 */
	private function canStillRead(DocumentSession $session, array &$readableByLink): bool
	{
		$sessionUserId = $session->getUserId();
		$securityContext = $this->object->getStorage()?->getSecurityContext($sessionUserId);
		if ($securityContext === null)
		{
			return true;
		}

		$unifiedLinkAccessLevel = UnifiedLinkAccessLevel::Denied;
		$this->supportsUnifiedLink ??= $this->object->supportsUnifiedLink();
		if ($this->supportsUnifiedLink)
		{
			$attachedObject = $session->getContext()?->getAttachedObject();
			$unifiedLinkAccessLevel = ServiceLocator::getInstance()
				->get(UnifiedLinkAccessService::class)
				->check($this->object, $attachedObject, $sessionUserId)
			;
		}

		$canRead = $session->canRead($securityContext);
		$canReadByLink = $unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Read->value;

		return $canRead || $canReadByLink || $this->canReadByExternalLink($session, $readableByLink);
	}
}
