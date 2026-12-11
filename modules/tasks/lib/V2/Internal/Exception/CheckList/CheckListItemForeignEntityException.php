<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\CheckList;

use Bitrix\Main\SystemException;

class CheckListItemForeignEntityException extends SystemException
{
	public function __construct(
		private readonly int $itemId,
		private readonly int $entityId,
	)
	{
		parent::__construct("Check list item {$itemId} does not belong to entity {$entityId}");
	}

	public function getItemId(): int
	{
		return $this->itemId;
	}

	public function getEntityId(): int
	{
		return $this->entityId;
	}
}
