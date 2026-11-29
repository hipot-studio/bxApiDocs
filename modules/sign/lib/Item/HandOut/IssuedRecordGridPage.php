<?php

namespace Bitrix\Sign\Item\HandOut;

final class IssuedRecordGridPage
{
	/**
	 * @param list<IssuedRecord> $records
	 * @param int|null $totalCount null when the page was read without counting the rows behind it
	 */
	public function __construct(
		public readonly array $records,
		public readonly ?int $totalCount,
	)
	{
	}
}
