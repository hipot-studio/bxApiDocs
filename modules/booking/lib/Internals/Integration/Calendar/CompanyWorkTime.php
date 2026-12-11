<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Calendar;

use Bitrix\Booking\Entity\Slot\Range;

class CompanyWorkTime
{
	public function __construct(
		public readonly int $from,
		public readonly int $to,
		public readonly array $weekDays,
	)
	{
	}

	public static function createFromRange(Range $range): self
	{
		return new self(
			from: $range->getFrom(),
			to: $range->getTo(),
			weekDays: array_values($range->getWeekDays()),
		);
	}
}
