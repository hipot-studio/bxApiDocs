<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Type\Date;

/**
 * A date of the runs earlier than today of the user is closed for the changes of its stops: the driver, the place in
 * the sheet, the pin, the removal and the fields. The marks of the stops and the move of a visit to another date do
 * not follow the rule.
 */
class PastDateRule
{
	private const DATE_FORMAT = 'Y-m-d';

	public function refusal(Date $runDate, Date $today): ?Error
	{
		if ($runDate->format(self::DATE_FORMAT) < $today->format(self::DATE_FORMAT))
		{
			return new Error('The date is past', DeliveryErrorCode::DATE_PAST);
		}

		return null;
	}
}
