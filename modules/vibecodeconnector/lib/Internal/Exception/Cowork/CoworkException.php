<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Exception\Cowork;

use Bitrix\Main\SystemException;

abstract class CoworkException extends SystemException
{
	abstract public function getErrorCode(): string;
}
