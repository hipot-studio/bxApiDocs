<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\OnlyOffice\Service;

use Bitrix\Disk\BaseObject;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\Document\Models\DocumentSessionTable;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientFactory;
use Bitrix\Disk\Document\OnlyOffice\Clients\CommandService\CommandServiceClientInterface;
use Bitrix\Disk\Document\SessionTerminationService;
use Bitrix\Disk\File;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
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
	 * Keeps the record of a session whose drop the document server did not take, for a caller which repeats the
	 * termination later. Without it such a record is deleted as before.
	 *
	 * The record kept is no session any more: it is marked {@see DocumentSession::STATUS_DROP_PENDING}, which the
	 * save callback, the download of the document and the actions of its user do not take, so the key accepts no
	 * save of that user, the same as with the record deleted. Only the next termination finds it, to drop it again.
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

			$dropResult = $this->commandServiceClient->drop(
				$session->getExternalHash(),
				[(string)$session->getUserId()],
			);
			if (!$dropResult->isSuccess() && !$this->isDocumentKeyNotFound($dropResult))
			{
				$this->hasSessionsLeftOpen = true;
				if ($this->keepsSessionsOnFailedDrop && $session->isDropPending())
				{
					// to the end of the queue, so that the next round tries the others before this one again
					DocumentSessionTable::postponeDropPending((int)$session->getId());

					continue;
				}

				// a record which could not be marked is deleted as before: kept active, it would take saves and
				// come first in every next termination
				if ($this->keepsSessionsOnFailedDrop && $session->setAsDropPending())
				{
					continue;
				}
			}

			$session->delete();
		}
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

		foreach ($sessions as $session)
		{
			// it was ended by an earlier revoke, whatever the rights are now: only its drop is left to do
			if ($session->isDropPending())
			{
				$sessionsToDelete[] = $session;

				continue;
			}

			$typeAndRightsNotMatch = false;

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
}
