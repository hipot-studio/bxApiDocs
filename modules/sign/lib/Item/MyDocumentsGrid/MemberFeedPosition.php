<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Main\Type\DateTime;

/**
 * Where a member row stands in the unfiltered "My documents" feed: the keys the feed is ordered by,
 * without the row itself.
 */
final class MemberFeedPosition
{
	public function __construct(
		public readonly int $memberId,
		/** 0 for a row that waits for the employee's action, 1 for any other. */
		public readonly int $relevance,
		public readonly ?DateTime $eventDate,
	)
	{
	}
}
