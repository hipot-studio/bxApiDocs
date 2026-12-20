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
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\OnlyOffice\Save\RevokedOnKeyCheck;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Main\Config\ConfigurationException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\ObjectNotFoundException;
use Bitrix\Main\Result;
use Psr\Container\NotFoundExceptionInterface;

class OnlyOfficeSessionTerminationService implements SessionTerminationService
{
	private readonly CommandServiceClientInterface $commandServiceClient;
	private bool $hasSessionsLeftOpen = false;
	private bool $keepsSessionsOnFailedDrop = false;
	private ?\Closure $mayStartDrop = null;
	private bool $wasInterrupted = false;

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

	public function terminateSessionsByExternalLink(int $externalLinkId): void
	{
		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'=OBJECT_ID' => $this->object->getId(),
				'=EXTERNAL_LINK_ID' => $externalLinkId,
			],
		]);

		$this->terminateSessions($sessions);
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
	 */
	public function limitDropsBy(\Closure $mayStartDrop): void
	{
		$this->mayStartDrop = $mayStartDrop;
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
	 */
	private function terminateSessions(array $sessions): void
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

			if (!$session->isEdit())
			{
				$this->terminateAsBefore($session);

				continue;
			}

			if ($session->isDropPending())
			{
				$this->repeatDrop($session);

				continue;
			}

			// A connect or a callback coming while the drop is on its way has to see the terminated session already.
			// A session ended by another termination meanwhile keeps its status whatever this drop gives.
			$isTerminatedHere = $session->setAsTerminated();

			$dropResult = $this->drop($session);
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

			// a record which could not be marked waiting for a repeated drop is not kept, as before the repeats
			if (!$session->setAsDropPending())
			{
				$session->delete();
			}
		}
	}

	private function terminateAsBefore(DocumentSession $session): void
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

			if ($session->setAsDropPendingUnlessEnded())
			{
				return;
			}
		}

		$session->delete();
	}

	/**
	 * The session waits for a repeated drop. Once the server has taken it, the session goes together with the
	 * terminated sessions of its key: no final callback is bound to the key any more.
	 */
	private function repeatDrop(DocumentSession $session): void
	{
		$dropResult = $this->drop($session);
		if ($dropResult->isSuccess() || $this->isDocumentKeyNotFound($dropResult))
		{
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

	private function getSessionsToTerminate(): array
	{
		$sessionsToDelete = [];
		if (!$this->object instanceof File)
		{
			return $sessionsToDelete;
		}

		$supportsUnifiedLink = $this->object->supportsUnifiedLink();
		if ($supportsUnifiedLink)
		{
			$unifiedLinkAccessService = ServiceLocator::getInstance()->get(UnifiedLinkAccessService::class);
		}

		$sessions = DocumentSession::getModelList([
			'filter' => [
				'=SERVICE' => DocumentService::OnlyOffice->value,
				'OBJECT_ID' => $this->object->getId(),
				'@STATUS' => [DocumentSession::STATUS_ACTIVE, DocumentSession::STATUS_DROP_PENDING],
			],
			// the sessions still active first: a termination short of time ends them before the repeated drops,
			// which go as a queue, see DocumentSessionTable::postponeDropPending()
			'order' => ['STATUS' => 'ASC', 'CREATE_TIME' => 'ASC', 'ID' => 'ASC'],
		]);

		$revokedOnKeyCheck = ServiceLocator::getInstance()->get(RevokedOnKeyCheck::class);
		$editorsWithTheRight = $this->findEditorsWithTheRight($sessions, $revokedOnKeyCheck);
		foreach ($sessions as $session)
		{
			// it was ended by an earlier revoke, whatever the rights are now: only its drop is left to do
			if ($session->isDropPending())
			{
				$sessionsToDelete[] = $session;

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

			if (!$session->isView())
			{
				continue;
			}

			$sessionUserId = $session->getUserId();
			$securityContext = $this->object->getStorage()?->getSecurityContext($sessionUserId);
			if ($securityContext === null)
			{
				continue;
			}

			$unifiedLinkAccessLevel = UnifiedLinkAccessLevel::Denied;
			if ($supportsUnifiedLink)
			{
				$attachedObject = $session->getContext()?->getAttachedObject();
				$unifiedLinkAccessLevel = $unifiedLinkAccessService->check($this->object, $attachedObject, $sessionUserId);
			}

			$canRead = $session->canRead($securityContext);
			$canReadByLink = $unifiedLinkAccessLevel->value >= UnifiedLinkAccessLevel::Read->value;
			if (!($canRead || $canReadByLink))
			{
				$sessionsToDelete[] = $session;
			}
		}

		return $sessionsToDelete;
	}
}
