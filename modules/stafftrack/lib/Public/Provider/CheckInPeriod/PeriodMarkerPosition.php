<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\CheckInPeriod;

/**
 * Position of a marker in the order of a page: employee, start time in UTC, marker ID. The local day is not kept:
 * the day of a marker depends on the time zone of its points, while the start time alone tells where to read again.
 */
final class PeriodMarkerPosition
{
	public function __construct(
		public readonly int $userId,
		public readonly int $time,
		public readonly int $markerId,
	)
	{
	}

	public static function fromMarker(PeriodMarker $marker): self
	{
		return new self($marker->userId, $marker->time->getTimestamp(), $marker->id);
	}

	public function compareTo(self $other): int
	{
		return [$this->userId, $this->time, $this->markerId] <=> [$other->userId, $other->time, $other->markerId];
	}
}
