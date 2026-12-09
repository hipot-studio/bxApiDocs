<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Task;

use Bitrix\Main\SystemException;

class TaskMarkValidationException extends SystemException
{
	public const INVALID_TYPE = 1;
	public const INVALID_VALUE = 2;

	public function isInvalidType(): bool
	{
		return $this->getCode() === self::INVALID_TYPE;
	}
}
