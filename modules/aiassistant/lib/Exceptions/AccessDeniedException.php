<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Exceptions;

class AccessDeniedException extends DefinitionException
{
	public function __construct($message = "", $code = 0, $file = "", $line = 0, ?\Throwable $previous = null)
	{
		parent::__construct($message, 403, $file, $line, $previous);
	}
}
