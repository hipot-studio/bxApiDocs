<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Type;

/**
 * Where a handed-out document stands in the "My documents" feed: the keys the feed is ordered by,
 * without the record itself.
 */
final class IssuedRecordFeedPosition
{
	public function __construct(
		public readonly int $operationId,
		public readonly int $documentId,
		public readonly ?Type\DateTime $dateIssued,
	)
	{
	}
}
