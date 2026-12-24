<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Exceptions;

class ObjectNotFoundException extends DefinitionException
{
	public function __construct($message = "", $code = 0, $file = "", $line = 0, ?\Throwable $previous = null)
	{
		parent::__construct($message, 404, $file, $line, $previous);
	}
}
