<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Exception\Resource;

use Bitrix\Booking\Internals\Exception\Exception;

class ResourceCalendarAccessDeniedException extends Exception
{
	public function __construct(string $message, int $locationId)
	{
		$message = $message === '' ? 'Calendar room may not be booked by this user' : $message;

		parent::__construct(
			message: $message,
			code: self::CODE_RESOURCE_CALENDAR_ACCESS_DENIED,
		);

		$this->setIsPublic(true);
		$this->setCustomData(['locationId' => $locationId]);
	}
}
