<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Type;

/**
 * One document handed out to one employee: what they were given, within which operation and when.
 *
 * The snapshot is addressed by the member it was written for and not by the file behind it: the link to
 * a handed-out file is issued over that very member (API-05, subject `itemDocument`). A record whose
 * snapshot is gone carries no member at all - a link to a file that is not there opens with a refusal.
 */
final class IssuedRecord
{
	public function __construct(
		public readonly int $operationId,
		public readonly int $documentId,
		public readonly string $documentName,
		public readonly ?Type\DateTime $dateIssued,
		/** The member holding the snapshot of this document for this employee, if it is still there. */
		public readonly ?int $snapshotMemberId,
		public readonly ?int $sourceDocumentId = null,
		/** @var array<string, int|string|null> */
		public readonly array $context = [],
		/** The portal user who started the hand-out operation. */
		public readonly int $issuedById = 0,
	)
	{
	}
}
