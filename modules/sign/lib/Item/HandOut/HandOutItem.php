<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Contract;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\HandOut\FailureReason;
use Bitrix\Sign\Type\HandOut\HandOutItemStatus;

/**
 * One recipient of a hand-out operation. The date of the issue belongs to the position and not to the
 * files it produced: the files carry no date of their own, while the clean-up by term and the personal
 * list of documents both ask for it.
 *
 * A position that has not been reached yet carries no reason and no date - that is the normal state of
 * a waiting position, not a lost value.
 */
class HandOutItem implements Contract\Item
{
	public const DOCUMENT_RESULT_STATE_DONE = 'done';
	public const DOCUMENT_RESULT_STATE_ERROR = 'error';

	/**
	 * @param array<int, array{state: string, memberId: ?int, error: ?string}> $documentResults
	 */
	public function __construct(
		public int $handOutId,
		public int $userId,
		public HandOutItemStatus $status = HandOutItemStatus::Waiting,
		public ?FailureReason $failureReason = null,
		public ?string $failureDetails = null,
		public ?Type\DateTime $dateIssued = null,
		public bool $delivered = false,
		public ?int $id = null,
		public array $documentResults = [],
	)
	{
	}

	public function getId(): int
	{
		return $this->id ?? 0;
	}

	public function hasCompletedDocumentResult(int $sourceDocumentId): bool
	{
		$state = $this->documentResults[$sourceDocumentId]['state'] ?? null;

		return in_array($state, [self::DOCUMENT_RESULT_STATE_DONE, self::DOCUMENT_RESULT_STATE_ERROR], true);
	}

	public function isDocumentResultSuccessful(int $sourceDocumentId): bool
	{
		return ($this->documentResults[$sourceDocumentId]['state'] ?? null) === self::DOCUMENT_RESULT_STATE_DONE;
	}

	public function hasSuccessfulDocumentResult(): bool
	{
		foreach ($this->documentResults as $documentResult)
		{
			if (($documentResult['state'] ?? null) === self::DOCUMENT_RESULT_STATE_DONE)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<int> $sourceDocumentIds
	 */
	public function isDocumentKitComplete(array $sourceDocumentIds): bool
	{
		if ($sourceDocumentIds === [])
		{
			return false;
		}

		$checked = [];
		foreach ($sourceDocumentIds as $sourceDocumentId)
		{
			if ($sourceDocumentId < 1)
			{
				return false;
			}
			if (isset($checked[$sourceDocumentId]))
			{
				continue;
			}
			$checked[$sourceDocumentId] = true;

			if (!$this->isDocumentResultSuccessful($sourceDocumentId))
			{
				return false;
			}
		}

		return true;
	}
}
