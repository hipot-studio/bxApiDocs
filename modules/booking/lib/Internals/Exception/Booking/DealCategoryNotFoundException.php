<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\Booking;

use Bitrix\Booking\Internals\Exception\Exception;

class DealCategoryNotFoundException extends Exception
{
	public function __construct($message = '')
	{
		$message = $message === '' ? 'Deal category not found' : $message;
		$code = self::CODE_DEAL_CATEGORY_NOT_FOUND;

		parent::__construct(
			message: $message,
			code: $code,
		);
	}
}
