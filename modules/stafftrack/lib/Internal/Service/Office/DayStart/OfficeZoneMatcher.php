<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

use Bitrix\StaffTrack\Internal\Geo\Distance;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;

/**
 * Where a point of the place of a start stands against the zones of the offices. Nothing is stored and nothing is
 * decided here beyond the place: the admission, the settings and the shape of an answer belong to the callers.
 *
 * Both answers stand on the "circle of accuracy" - the point with its accuracy as a radius around it. A circle that
 * does not reach a zone is outside it for sure; a point in the zone with an accuracy no wider than the zone is inside;
 * anything in between is uncertain.
 *
 * Portal-wide checks use a latitude band followed by {@see Distance}. The nearest office is selected only among
 * zones containing the point whose radius is at least as large as its accuracy.
 */
class OfficeZoneMatcher
{
	/** Past this accuracy a point says nothing about any office: nothing is looked for. */
	public const MAX_ACCURACY_METERS = 10000;

	/** A point without an accuracy (the mobile check-in) counts as exact, and every zone grows by this much. */
	public const UNKNOWN_ACCURACY_MARGIN_METERS = 100;

	/** Meters the band of latitude is widened by, against the rounding of its own arithmetic. */
	private const SEARCH_MARGIN = 1;

	private PresenceService $presenceService;
	private OfficeRepository $officeRepository;

	public function __construct(?PresenceService $presenceService = null, ?OfficeRepository $officeRepository = null)
	{
		$this->presenceService = $presenceService ?? new PresenceService();
		$this->officeRepository = $officeRepository ?? new OfficeRepository();
	}

	/**
	 * The point against the zone of the office the employee is assigned to.
	 */
	public function matchOwnOffice(int $userId, float $latitude, float $longitude, float $accuracy): ZoneMatch
	{
		$zone = $this->presenceService->getOfficeZone($userId);
		if ($zone === null)
		{
			return ZoneMatch::NoOffice;
		}

		$distance = Distance::inMeters($latitude, $longitude, $zone['latitude'], $zone['longitude']);

		return self::judge($distance, max(0.0, $accuracy), (float)$zone['geoRadius']);
	}

	public function findOffice(float $latitude, float $longitude, float $accuracy): OfficeZoneMatch
	{
		return $this->findMatch($latitude, $longitude, $accuracy, selectOffice: true);
	}

	/** @param float|null $accuracy null when the client did not send one */
	public function matchAnyOffice(float $latitude, float $longitude, ?float $accuracy): ZoneMatch
	{
		return $this->findMatch($latitude, $longitude, $accuracy, selectOffice: false)->match;
	}

	private function findMatch(
		float $latitude,
		float $longitude,
		?float $accuracy,
		bool $selectOffice,
	): OfficeZoneMatch
	{
		if ($accuracy !== null && $accuracy > self::MAX_ACCURACY_METERS)
		{
			return new OfficeZoneMatch(ZoneMatch::Uncertain);
		}

		$margin = $accuracy === null ? self::UNKNOWN_ACCURACY_MARGIN_METERS : 0;
		$accuracy = max(0.0, $accuracy ?? 0.0);

		$maxRadius = $this->officeRepository->getMaxGeoRadius();
		if ($maxRadius === null || $maxRadius <= 0)
		{
			return new OfficeZoneMatch(ZoneMatch::NoOffice);
		}

		$meters = $maxRadius + $margin + (int)ceil($accuracy) + self::SEARCH_MARGIN;
		$band = $this->officeRepository->iterateOfficeZonesByLatitudeBand($latitude, $meters);

		$isTouched = false;
		$closest = null;
		$closestDistance = INF;
		foreach ($band as $office)
		{
			$officeLatitude = (float)$office['LATITUDE'];
			$officeLongitude = (float)$office['LONGITUDE'];
			$radius = (int)$office['GEO_RADIUS'];
			if (!($radius > 0 && abs($officeLatitude) <= 90 && abs($officeLongitude) <= 180))
			{
				continue;
			}

			$distance = Distance::inMeters($latitude, $longitude, $officeLatitude, $officeLongitude);
			$match = self::judge($distance, $accuracy, $radius + $margin);
			if ($match !== ZoneMatch::Inside)
			{
				$isTouched = $isTouched || $match === ZoneMatch::Uncertain;
				continue;
			}

			if (!$selectOffice)
			{
				return new OfficeZoneMatch(ZoneMatch::Inside);
			}

			$id = (int)$office['ID'];
			if (
				$closest !== null
				&& ($distance > $closestDistance || ($distance === $closestDistance && $id >= $closest['id']))
			)
			{
				continue;
			}

			$closest = [
				'id' => $id,
				'latitude' => $officeLatitude,
				'longitude' => $officeLongitude,
				'geoRadius' => $radius,
			];
			$closestDistance = $distance;
		}

		return $closest === null
			? new OfficeZoneMatch($isTouched ? ZoneMatch::Uncertain : ZoneMatch::Outside)
			: new OfficeZoneMatch(ZoneMatch::Inside, $closest)
		;
	}

	private static function judge(float $distance, float $accuracy, float $radius): ZoneMatch
	{
		if (!self::touches($distance, $accuracy, $radius))
		{
			return ZoneMatch::Outside;
		}

		return $distance <= $radius && $accuracy <= $radius ? ZoneMatch::Inside : ZoneMatch::Uncertain;
	}

	private static function touches(float $distance, float $accuracy, float $radius): bool
	{
		return $distance - $accuracy <= $radius;
	}
}
