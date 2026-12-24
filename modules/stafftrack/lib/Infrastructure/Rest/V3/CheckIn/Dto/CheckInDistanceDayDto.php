<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\DayDistance;

final class CheckInDistanceDayDto extends Dto
{
	#[Description('Day in the employee time zone, YYYY-MM-DD.')]
	public string $date;

	#[Description('Distance along the mobile points of the day in their order, in kilometers rounded to meters.')]
	public float $distanceKm;

	#[Description('Number of mobile points with a location the distance is counted by. Web check-ins are not counted.')]
	public int $pointCount;

	#[Description('Some points of the day lost their location by the retention policy and are not counted.')]
	public bool $hasRemovedGeo;

	#[Description('The day no longer accepts new points, so its distance will not change.')]
	public bool $isClosed;

	#[Description('Longest time between two neighbouring points of the day in seconds.')]
	public int $longestGapSec;

	public static function fromDayDistance(DayDistance $day, float $distanceKm): self
	{
		$dto = new self();
		$dto->date = $day->date;
		$dto->distanceKm = $distanceKm;
		$dto->pointCount = $day->pointCount;
		$dto->hasRemovedGeo = $day->hasRemovedGeo;
		$dto->isClosed = $day->isClosed;
		$dto->longestGapSec = $day->longestGapSec;

		return $dto;
	}
}
