<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A backend event of an AI node callback could not be dispatched or is still being dispatched;
 * the callback has to be redelivered.
 */
class QueueEventDispatchException extends RuntimeException
{
	public function __construct(string $message = 'AI node queue event could not be dispatched.', ?Throwable $previous = null)
	{
		parent::__construct($message, 0, $previous);
	}
}
