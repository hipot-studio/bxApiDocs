<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Contract;
use Bitrix\Sign\Type;
use Bitrix\Sign\Type\HandOut\ArchiveStatus;
use Bitrix\Sign\Type\HandOut\DeliveryMethod;
use Bitrix\Sign\Type\HandOut\HandOutStatus;

/**
 * One hand-out of documents made by one press of the button. The composition of the operation is kept
 * by its positions and never grows later: the recipients are expanded at the press, while the snapshot
 * of a document appears only after the queue has reached that position.
 *
 * The moment the operation closed and the mark of its summary are the pair the repeats of that summary
 * stand on, and they are to the operation what DATE_ISSUED and DELIVERED are to one of its positions.
 */
class HandOut implements Contract\Item, Contract\Item\ItemWithOwner
{
	/**
	 * @param list<int> $templateIds
	 * @param list<DeliveryMethod> $deliveryMethods
	 * @param list<int> $documentIds
	 */
	public function __construct(
		public int $createdById,
		public array $templateIds,
		public array $deliveryMethods,
		public int $recipientCount,
		public int $documentCount,
		public Type\DateTime $queuedAt,
		public Type\DateTime $expiresAt,
		public HandOutStatus $status = HandOutStatus::Queued,
		public ?Type\DateTime $closedAt = null,
		public bool $summaryDelivered = false,
		public ?ArchiveStatus $archiveStatus = null,
		public ?Type\DateTime $archiveStartedAt = null,
		public ?int $archiveFileId = null,
		public int $archiveAttemptCount = 0,
		public ?int $id = null,
		public array $documentIds = [],
		public ?int $wizardOperationId = null,
	)
	{
	}

	public function getId(): int
	{
		return $this->id ?? 0;
	}

	public function getOwnerId(): int
	{
		return $this->createdById;
	}
}
