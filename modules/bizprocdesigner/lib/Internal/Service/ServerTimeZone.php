<?php

declare(strict_types=1);

namespace Bitrix\BizprocDesigner\Internal\Service;

/**
 * The time zone of PHP date() in the process serving the request: the zone ConvertTimeStamp(..., 'FULL') formats
 * the date of the pause dialog in. Neither the default_time_zone option of main nor CTimeZone affect date(), so
 * they take no part here.
 */
final class ServerTimeZone
{
	/**
	 * Read at the call rather than at construction: the zone of the process may change after the object is made.
	 */
	public function getName(): string
	{
		return date_default_timezone_get();
	}
}
