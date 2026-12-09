<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;

/**
 * The deadline of the activity a manager gets for a stop on issue (AC-052): the end of the window of the client on the
 * date of the runs, 19:00 of that date when the window has no end. The window is read in the time zone of the issuer.
 */
class ActivityDeadline
{
	/** 19:00 in minutes from midnight. */
	private const DEFAULT_END = 1140;

	/**
	 * @param int|null $windowTo the end of the window in minutes from midnight
	 * @param int $offsetSeconds the offset of the time zone of the issuer to the time zone of the server
	 * @return DateTime the deadline in the time of the server
	 */
	public function compute(Date $date, ?int $windowTo, int $offsetSeconds): DateTime
	{
		$end = $windowTo ?? self::DEFAULT_END;

		$deadline = (new DateTime($date->format('Y-m-d'), 'Y-m-d'))->setTime(intdiv($end, 60), $end % 60);
		if ($offsetSeconds !== 0)
		{
			$deadline->add(($offsetSeconds > 0 ? '-' : '') . 'PT' . abs($offsetSeconds) . 'S');
		}

		return $deadline;
	}
}
