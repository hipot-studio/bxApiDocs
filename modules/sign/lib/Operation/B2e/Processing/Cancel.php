<?php

namespace Bitrix\Sign\Operation\B2e\Processing;

use Bitrix\Main;
use Bitrix\Sign\Contract;
use Bitrix\Sign\Item;
use Bitrix\Sign\Operation\SigningStop;
use Bitrix\Sign\Repository\DocumentRepository;
use Bitrix\Sign\Service\Container;

/**
 * The decision of the representative to cancel a document an employee has sent: the reason is stored
 * and the document is stopped. The employee reads the reason under the status of the application and
 * in the history, and the application does not come back for a rework.
 *
 * Whose decision it is and whether its turn has come the caller answers for.
 *
 * @see \Bitrix\Sign\Controllers\V1\B2e\Document\Processing::cancelAction()
 */
final class Cancel implements Contract\Operation
{
	public const REASON_MAX_LENGTH = 2000;

	private readonly DocumentRepository $documentRepository;

	public function __construct(
		private readonly Item\Document $document,
		private readonly string $reason,
		private readonly int $userId,
		?DocumentRepository $documentRepository = null,
	)
	{
		$this->documentRepository = $documentRepository ?? Container::instance()->getDocumentRepository();
	}

	public function launch(): Main\Result
	{
		$result = new Main\Result();

		$documentId = (int)($this->document->id ?? 0);
		if ($documentId < 1)
		{
			return $result->addError(new Main\Error('Empty document ID.'));
		}

		$reason = trim($this->reason);
		if ($reason === '')
		{
			// The dialog of the decision asks for the reason, and the refusal of an empty one
			// belongs here as well: the action is reachable without that dialog.
			return $result->addError(new Main\Error('Reason of the cancellation is empty.'));
		}

		if (mb_strlen($reason) > self::REASON_MAX_LENGTH)
		{
			return $result->addError(new Main\Error('Reason of the cancellation is too long.'));
		}

		// The reason is stored before the stop and not after it: the record of the history is written
		// by the change of the status, and the document it reads is the stored one.
		$this->storeReason($documentId, $reason);

		return SigningStop::createByDocument($this->document, $this->userId, $this->documentRepository)->launch();
	}

	/**
	 * The reason of the first decision is the one the employee reads, so a reason already stored is
	 * never rewritten. A lost write is no refusal of the run: a stop that failed on the transport is
	 * asked for again, and by then the reason of this very decision is already in place.
	 */
	private function storeReason(int $documentId, string $reason): void
	{
		if ($this->documentRepository->setCancelReasonIfEmpty($documentId, $reason))
		{
			$this->document->cancelReason = $reason;

			return;
		}

		$this->document->cancelReason = $this->documentRepository->getById($documentId)?->cancelReason;
	}
}
