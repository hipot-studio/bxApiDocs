<?php

namespace Bitrix\Sign\Item\HandOut;

use Bitrix\Sign\Type;

/**
 * One page of the composition of a hand-out operation, together with the summary of the whole of it.
 *
 * The summary comes with every page on purpose: the page is read while the queue is still working, so
 * the numbers a page of positions is shown next to have to be the numbers of the operation and not of
 * the rows that happened to fit.
 */
final class CompositionPage
{
	public function __construct(
		public readonly HandOutItemCollection $items,
		public readonly int $page,
		public readonly int $pageSize,
		public readonly int $totalCount,
		public readonly int $issuedCount,
		/** Recipients who did not get their documents: the skipped ones and the failed ones alike. */
		public readonly int $failedCount,
		public readonly ?Type\DateTime $lastIssuedAt,
	)
	{
	}
}
