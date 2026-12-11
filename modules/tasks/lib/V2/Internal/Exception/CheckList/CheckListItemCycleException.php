<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\CheckList;

use Bitrix\Main\SystemException;

class CheckListItemCycleException extends SystemException
{
	public function __construct(
		private readonly int $itemId,
		private readonly int $parentId,
	)
	{
		parent::__construct("Check list item {$itemId} cannot be moved under item {$parentId}: it would make a cycle");
	}

	public function getItemId(): int
	{
		return $this->itemId;
	}

	public function getParentId(): int
	{
		return $this->parentId;
	}
}
