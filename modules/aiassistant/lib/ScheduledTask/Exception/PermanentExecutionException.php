<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Exception;

class PermanentExecutionException extends \RuntimeException
{
	public function __construct(
		public readonly string $errorCode,
		public readonly bool $stopTask = false,
		string $message = '',
		?\Throwable $previous = null,
	)
	{
		parent::__construct($message, 0, $previous);
	}
}
