<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Provider\Params\CheckList;

/**
 * Which item the description of a future task is asked for, and whose reading it is.
 */
class ItemTaskDescriptionParams
{
	public function __construct(
		public readonly int $itemId,
		public readonly int $userId,
	)
	{

	}
}
