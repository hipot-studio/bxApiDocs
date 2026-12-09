<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\CheckList;

use Bitrix\Main\SystemException;

class TaskLinkException extends SystemException
{
	public const CODE_FEATURE_DISABLED = 1;
	public const CODE_ROOT_ITEM = 2;
	public const CODE_ITEM_ALREADY_LINKED = 3;
	public const CODE_ACCESS_DENIED = 4;
	public const CODE_ITEM_NOT_FOUND = 5;
	public const CODE_LINK_NOT_FOUND = 6;

	public function isItemAlreadyLinked(): bool
	{
		return $this->getCode() === self::CODE_ITEM_ALREADY_LINKED;
	}
}
