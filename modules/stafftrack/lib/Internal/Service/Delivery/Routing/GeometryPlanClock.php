<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

/** The seconds of the day for which both departure rounding and base availability decisions stay the same. */
final class GeometryPlanClock
{
	public function __construct(
		public ?int $from,
		public ?int $to,
	)
	{
	}

	public function recordGateCheck(int $visitAt, int $notBefore): void
	{
		if ($visitAt < $notBefore)
		{
			$this->from = max($this->from ?? $notBefore, $visitAt + 1);
		}
		else
		{
			$this->to = min($this->to ?? $notBefore, $visitAt);
		}
	}
}
