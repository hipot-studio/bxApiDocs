<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Repository;

use Bitrix\Main\Type\Date;

interface CreatedBookingCountRepositoryInterface
{
	public function getCountOfNotDeletedCreatedInPeriod(Date $from, Date $to): int;
}
