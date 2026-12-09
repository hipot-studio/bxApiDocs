<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\Params\CheckList;

/**
 * Which links of a task are asked about and whose reading it is.
 *
 * An empty list of items asks about the whole task, and so does a list longer than the provider carries: the
 * caller never has to split its question into pages.
 */
class ItemLinkParams
{
	/**
	 * @param int[] $itemIds
	 */
	public function __construct(
		public readonly int $taskId,
		public readonly int $userId,
		public readonly array $itemIds = [],
	)
	{

	}
}
