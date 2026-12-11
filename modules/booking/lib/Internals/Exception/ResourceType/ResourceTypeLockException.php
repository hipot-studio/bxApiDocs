<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\ResourceType;

use Bitrix\Booking\Internals\Exception\Exception;

class ResourceTypeLockException extends Exception
{
	public function __construct($message = '')
	{
		$message = $message === '' ? 'Failed locking resource types for writing' : $message;

		parent::__construct(
			message: $message,
			code: self::CODE_RESOURCE_TYPE_LOCK,
		);
	}
}
