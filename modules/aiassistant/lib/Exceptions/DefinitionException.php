<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Exceptions;

use Bitrix\Main\SystemException;

abstract class DefinitionException extends SystemException
{
	public function __construct($message = "", $code = 400, $file = "", $line = 0, ?\Throwable $previous = null)
	{
		parent::__construct($message, $code, $file, $line, $previous);
	}
}
