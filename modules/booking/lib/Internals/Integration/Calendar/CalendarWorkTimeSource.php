<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

class CalendarWorkTimeSource implements CompanyWorkTimeSourceInterface
{
	public function get(): CompanyWorkTime
	{
		return CompanyWorkTime::createFromRange(Schedule::getRange());
	}
}
