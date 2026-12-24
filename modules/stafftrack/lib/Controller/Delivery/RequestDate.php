<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Controller\Delivery;

use Bitrix\Main\Type\Date;

/**
 * The date of a request of the deliveries section: `YYYY-MM-DD` of an existing day.
 */
final class RequestDate
{
	/** The text of the error a controller adds when {@see self::read()} finds no date. */
	public const INVALID_MESSAGE = 'The date is not in the YYYY-MM-DD form';

	private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})$/D';

	/**
	 * @return Date|null null when the value is not a date
	 */
	public static function read(string $value): ?Date
	{
		if (
			!preg_match(self::PATTERN, $value, $matches)
			|| !checkdate((int)$matches[2], (int)$matches[3], (int)$matches[1])
		)
		{
			return null;
		}

		return new Date($value, 'Y-m-d');
	}
}
