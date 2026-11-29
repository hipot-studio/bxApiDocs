<?php

namespace Bitrix\Sign\Item\HandOut;

/**
 * One page of the documents handed out to an employee. The page is cut by the positions of the
 * operations they were handed out within, so the documents of one hand-out are never split in two.
 */
final class IssuedRecordPage
{
	/**
	 * @param list<IssuedRecord> $records
	 * @param int|null $nextCursorId the position the next page continues from; null on the last page
	 */
	public function __construct(
		public readonly array $records,
		public readonly ?int $nextCursorId,
	)
	{
	}
}
