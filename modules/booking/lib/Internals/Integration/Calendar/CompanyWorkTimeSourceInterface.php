<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

interface CompanyWorkTimeSourceInterface
{
	public function get(): CompanyWorkTime;
}
