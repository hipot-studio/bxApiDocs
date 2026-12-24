<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\CheckIn\Dto;

use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\DayDistance;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodDistance;

final class CheckInDistanceDto extends Dto
{
	private const METERS_IN_KILOMETER = 1000;
	private const KILOMETER_PRECISION = 3;
	private const DATE_FORMAT = 'Y-m-d';

	#[Description('Employee the distance is counted for.')]
	public int $userId;

	#[Description('First day of the period in the employee time zone, YYYY-MM-DD.')]
	public string $dateFrom;

	#[Description('Last day of the period in the employee time zone, YYYY-MM-DD.')]
	public string $dateTo;

	#[Description('Distance of the whole period in kilometers, the sum of the days.')]
	public float $totalKm;

	#[ElementType(CheckInDistanceDayDto::class)]
	#[Description('Every day of the period, a day without points has zero distance.')]
	public DtoCollection $days;

	public static function fromPeriodDistance(PeriodDistance $distance): self
	{
		$dto = new self();
		$dto->userId = $distance->userId;
		$dto->dateFrom = $distance->period->from->format(self::DATE_FORMAT);
		$dto->dateTo = $distance->period->to->format(self::DATE_FORMAT);
		$dto->totalKm = self::toKilometers($distance->totalMeters);
		$dto->days = new DtoCollection(CheckInDistanceDayDto::class);
		foreach ($distance->days as $day)
		{
			$dto->days->add(CheckInDistanceDayDto::fromDayDistance($day, self::toKilometers($day->meters)));
		}

		return $dto;
	}

	private static function toKilometers(int $meters): float
	{
		return round($meters / self::METERS_IN_KILOMETER, self::KILOMETER_PRECISION);
	}
}
