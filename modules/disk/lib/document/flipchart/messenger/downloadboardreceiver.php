<?php

namespace Bitrix\Disk\Document\Flipchart\Messenger;

use Bitrix\Disk\Configuration;
use Bitrix\Disk\Document\Flipchart\BoardService;
use Bitrix\Disk\Document\Models\DocumentService;
use Bitrix\Disk\Document\Models\DocumentSession;
use Bitrix\Disk\ExternalLink;
use Bitrix\Disk\Internal\Access\UnifiedLink\ExternalLinkAccessCheckHandler;
use Bitrix\Disk\Internal\Access\UnifiedLink\UnifiedLinkAccessLevel;
use Bitrix\Disk\Internal\Service\ExternalLink\ExternalLinkPasswordService;
use Bitrix\Disk\Internal\Service\UnifiedLink\UnifiedLinkAccessService;
use Bitrix\Disk\Public\Provider\ExternalLinkProvider;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Messenger\Entity\MessageInterface;
use Bitrix\Main\Messenger\Receiver\AbstractReceiver;

class DownloadBoardReceiver extends AbstractReceiver
{

	protected function process(MessageInterface $message): void
	{
		// With the deferred save switched off the queued tail is acknowledged without touching the board.
		if (!Configuration::isDeferredBoardSaveEnabled())
		{
			return;
		}

		if (
			!($message instanceof DownloadBoardMessage)
			|| !is_int($message->sessionId)
			|| $message->sessionId <= 0
			|| !is_int($message->objectId)
			|| $message->objectId <= 0
			|| !is_int($message->userId)
			|| (
				$message->documentId !== null
				&& !$this->isExternalKeyOfObject($message->documentId, $message->objectId)
			)
		)
		{
			return;
		}

		$session = DocumentSession::load([
			'=ID' => $message->sessionId,
			'=OBJECT_ID' => $message->objectId,
			'=USER_ID' => $message->userId,
			'=SERVICE' => DocumentService::FlipChart->value,
			'=TYPE' => DocumentSession::TYPE_EDIT,
			// A board in the trash keeps its save while its kick is not taken yet, see TrashSessionTerminator.
			'@STATUS' => [
				DocumentSession::STATUS_ACTIVE,
				DocumentSession::STATUS_NON_ACTIVE,
				DocumentSession::STATUS_DROP_PENDING_KEEPS_SAVE,
			],
			'IS_EXCLUSIVE' => false,
			'VERSION_ID' => null,
		]);
		if (!$session || !$this->canSave($session))
		{
			return;
		}
		$boardService = new BoardService($session);
		$boardService->saveDocument(
			$message->isNewBoard,
			$message->attempt,
			$message->authorId,
			$message->documentId,
		);
	}

	private function isExternalKeyOfObject(mixed $documentId, int $objectId): bool
	{
		if (!is_string($documentId) || !str_contains($documentId, '-'))
		{
			return false;
		}

		// Only the structure is checked: without an explicit salt it is derived from the host of the hit.
		return BoardService::getSiteIdFromExternal($documentId) !== ''
			&& BoardService::getDocumentIdAndVersionFromExternal($documentId) === [(string)$objectId];
	}

	private function canSave(DocumentSession $session): bool
	{
		$file = $session->getObject();
		$storage = $file?->getStorage();
		if (!$file || !$storage)
		{
			return false;
		}

		$context = $session->getContextRaw() === null ? null : $session->getContext();
		$externalLinkId = $session->getExternalLinkId() ?? $context?->getExternalLinkId();
		$locator = ServiceLocator::getInstance();
		if ($externalLinkId !== null)
		{
			if ($context?->getExternalLinkId() !== null && $context->getExternalLinkId() !== $externalLinkId)
			{
				return false;
			}
			$externalLink = ExternalLink::loadById($externalLinkId);
			if (!$externalLink)
			{
				return false;
			}

			// The original session already passed the link password check in the opening request.
			$level = (new ExternalLinkAccessCheckHandler(
				externalLinkProvider: $locator->get(ExternalLinkProvider::class),
				externalLinkPasswordService: $locator->get(ExternalLinkPasswordService::class),
				shouldCheckPassword: false,
				externalLink: $externalLink,
				attachedObject: $context?->getAttachedObject(),
			))->check($file);
			if ($level === UnifiedLinkAccessLevel::Edit)
			{
				return true;
			}
			if ($level !== UnifiedLinkAccessLevel::Read || $session->getUserId() <= 0)
			{
				return false;
			}

			// A view link opens an editing session only on the strength of a direct right of the participant.
			return $storage->getProxyType()->getSecurityContextByUser($session->getUserId())
				->canUpdate($session->getObjectId());
		}

		// A fresh context avoids permission decisions cached by earlier deliveries in this worker.
		$securityContext = $storage->getProxyType()->getSecurityContextByUser($session->getUserId());
		$canEdit = $context === null
			? $securityContext->canUpdate($session->getObjectId())
			: $session->canEdit($securityContext);
		if ($canEdit)
		{
			return true;
		}

		return $file->supportsUnifiedLink()
			&& $locator->get(UnifiedLinkAccessService::class)
				->checkUnifiedLinkSource($file, $session->getUserId()) === UnifiedLinkAccessLevel::Edit;
	}
}
