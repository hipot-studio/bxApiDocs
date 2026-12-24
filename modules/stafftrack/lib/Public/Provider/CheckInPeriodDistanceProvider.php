<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Service\CheckIn\PeriodPointStream;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\DayDistance;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\LocalPeriod;
use Bitrix\StaffTrack\Public\Provider\CheckInPeriod\PeriodDistance;
use Bitrix\StaffTrack\Public\Services\PointAcceptanceService;

class CheckInPeriodDistanceProvider
{
	private const ZERO_COORDINATE = 1e-6;

	private readonly PeriodPointStream $stream;

	public function __construct(?PeriodPointStream $stream = null)
	{
		$this->stream = $stream ?? new PeriodPointStream();
	}

	public function get(int $userId, LocalPeriod $period): PeriodDistance
	{
		if (!$this->isRolloutEnabled($userId))
		{
			return new PeriodDistance($userId, $period, 0, []);
		}

		$accumulators = [];
		foreach ($period->days() as $date)
		{
			$accumulators[$date] = [
				'meters' => 0.0,
				'pointCount' => 0,
				'hasRemovedGeo' => false,
				'longestGapSec' => 0,
				'previous' => null,
			];
		}

		foreach ($this->stream->iterate($userId, $period, coordinatesOnly: true) as $row)
		{
			$date = $row['LOCAL_DATE'];
			if (!isset($accumulators[$date]))
			{
				continue;
			}

			if ($row['GEO_REMOVED'])
			{
				$accumulators[$date]['hasRemovedGeo'] = true;
			}

			$point = self::toCountedPoint($row);
			if ($point !== null)
			{
				$accumulators[$date] = self::addPoint($accumulators[$date], $point);
			}
		}

		$days = [];
		$totalMeters = 0;
		foreach ($accumulators as $date => $day)
		{
			$meters = (int)round($day['meters']);
			$totalMeters += $meters;
			$days[] = new DayDistance(
				date: (string)$date,
				meters: $meters,
				pointCount: $day['pointCount'],
				hasRemovedGeo: $day['hasRemovedGeo'],
				isClosed: $this->isDateClosed((string)$date),
				longestGapSec: $day['longestGapSec'],
			);
		}

		return new PeriodDistance($userId, $period, $totalMeters, $days);
	}

	protected function isRolloutEnabled(int $userId): bool
	{
		return Feature::isCheckInRolloutEnabled($userId);
	}

	protected function isDateClosed(string $date): bool
	{
		return PointAcceptanceService::isDateClosedToNewPoints($date);
	}

	/**
	 * @param array{0: float, 1: float, 2: int} $point
	 */
	private static function addPoint(array $day, array $point): array
	{
		$previous = $day['previous'];
		if ($previous !== null)
		{
			$day['meters'] += Distance::inMeters($previous[0], $previous[1], $point[0], $point[1]);
			$day['longestGapSec'] = max($day['longestGapSec'], $point[2] - $previous[2]);
		}

		$day['pointCount']++;
		$day['previous'] = $point;

		return $day;
	}

	/**
	 * @return array{0: float, 1: float, 2: int}|null
	 */
	private static function toCountedPoint(array $row): ?array
	{
		if ($row['SOURCE'] === CheckInSource::WEB->value)
		{
			return null;
		}

		$latitude = $row['LATITUDE'] ?? null;
		$longitude = $row['LONGITUDE'] ?? null;
		if ($latitude === null || $latitude === '' || $longitude === null || $longitude === '')
		{
			return null;
		}

		$latitude = (float)$latitude;
		$longitude = (float)$longitude;
		if (abs($latitude) < self::ZERO_COORDINATE && abs($longitude) < self::ZERO_COORDINATE)
		{
			return null;
		}

		return [$latitude, $longitude, $row['DATE_CREATE']->getTimestamp()];
	}
}
