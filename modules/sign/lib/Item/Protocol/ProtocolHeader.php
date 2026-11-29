<?php

namespace Bitrix\Sign\Item\Protocol;

use Bitrix\Sign\Contract;

final class ProtocolHeader implements Contract\Item
{
	public function __construct(
		public readonly string $documentTitle,
		public readonly string $status,
		public readonly int $signedCount,
		public readonly int $signersTotal,
		public readonly int $approvedCount,
		public readonly int $reviewersTotal,
		/**
		 * Those who filled the document in, counted apart from those who endorsed it: an editor is asked to
		 * put the data in and never asked to endorse anything, so summed together with reviewers he would be
		 * shown to the reader of the protocol as an endorsement that nobody gave.
		 */
		public readonly int $filledCount,
		public readonly int $editorsTotal,
		public readonly ?string $completedAt,
		public readonly ?array $stoppedBy,
		public readonly string $documentNumber,
		public readonly string $processId,
		public readonly bool $isFinal,
		public readonly int $membersTotal,
		public readonly bool $signatureDataAvailable,
		public readonly ?string $companyName = null,
		/**
		 * Members of the document by the state they are in. The three are one split of the same people -
		 * everybody is counted once - and they are summed over the whole document: counted over the page being
		 * read, they would change under a reader who only turned to the next one.
		 */
		public readonly int $stateDoneCount = 0,
		public readonly int $stateAwaitingCount = 0,
		/** Those the reader has to attend to: a member who refused and one whose signing was stopped. */
		public readonly int $stateAttentionCount = 0,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'documentTitle' => $this->documentTitle,
			'status' => $this->status,
			'signedCount' => $this->signedCount,
			'signersTotal' => $this->signersTotal,
			'approvedCount' => $this->approvedCount,
			'reviewersTotal' => $this->reviewersTotal,
			'filledCount' => $this->filledCount,
			'editorsTotal' => $this->editorsTotal,
			'completedAt' => $this->completedAt,
			'stoppedBy' => $this->stoppedBy,
			'documentNumber' => $this->documentNumber,
			'processId' => $this->processId,
			'isFinal' => $this->isFinal,
			'membersTotal' => $this->membersTotal,
			'signatureDataAvailable' => $this->signatureDataAvailable,
			'companyName' => $this->companyName,
			'stateDoneCount' => $this->stateDoneCount,
			'stateAwaitingCount' => $this->stateAwaitingCount,
			'stateAttentionCount' => $this->stateAttentionCount,
		];
	}
}
