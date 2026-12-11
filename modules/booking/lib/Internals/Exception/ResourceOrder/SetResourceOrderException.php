<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\ResourceOrder;

use Bitrix\Booking\Internals\Exception\Exception;

class SetResourceOrderException extends Exception
{
	public function __construct($message = '', \Throwable|null $previous = null)
	{
		$message = $message === '' ? 'Failed setting personal resource order' : $message;
		$code = self::CODE_RESOURCE_ORDER_SET;

		parent::__construct(
			message: $message,
			code: $code,
			previous: $previous,
		);
	}
}
