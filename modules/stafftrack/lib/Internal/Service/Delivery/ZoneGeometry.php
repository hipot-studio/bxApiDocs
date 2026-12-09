<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

/**
 * The geometry of a delivery zone: up to ten contours of [lat, lon] vertices, without holes. A point is in the
 * zone when it is inside any of its contours by the even-odd rule, so a self-intersecting contour is not refused.
 * Computed here rather than in the database: MySQL 5.6 and PostgreSQL 11 share no spatial model.
 */
class ZoneGeometry
{
	private const MIN_PARTS = 1;
	private const MAX_PARTS = 10;
	private const MIN_VERTICES = 3;
	private const MAX_VERTICES = 500;
	private const LATITUDE_LIMIT = 90;
	private const LONGITUDE_LIMIT = 180;

	/**
	 * Returns whether the parts make a zone: 1 to 10 contours of 3 to 500 vertices [lat, lon] each, every
	 * coordinate a number, the latitude within [-90, 90] and the longitude within [-180, 180].
	 *
	 * @param array $parts
	 * @return bool
	 */
	public function validate(array $parts): bool
	{
		if (!$this->isListOfSize($parts, self::MIN_PARTS, self::MAX_PARTS))
		{
			return false;
		}

		foreach ($parts as $part)
		{
			if (!$this->isValidPart($part))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the box of all the parts.
	 *
	 * @param list<list<array{float|int, float|int}>> $parts Contours accepted by validate().
	 * @return array{minLat: float, maxLat: float, minLon: float, maxLon: float}
	 */
	public function bbox(array $parts): array
	{
		$box = [
			'minLat' => INF,
			'maxLat' => -INF,
			'minLon' => INF,
			'maxLon' => -INF,
		];

		foreach ($parts as $part)
		{
			foreach ($part as [$latitude, $longitude])
			{
				$box['minLat'] = min($box['minLat'], (float)$latitude);
				$box['maxLat'] = max($box['maxLat'], (float)$latitude);
				$box['minLon'] = min($box['minLon'], (float)$longitude);
				$box['maxLon'] = max($box['maxLon'], (float)$longitude);
			}
		}

		return $box;
	}

	/**
	 * Returns whether the point is inside any of the parts: the box of all of them first, then the even-odd
	 * rule over each contour.
	 *
	 * @param list<list<array{float|int, float|int}>> $parts Contours accepted by validate().
	 * @param float $latitude
	 * @param float $longitude
	 * @return bool
	 */
	public function contains(array $parts, float $latitude, float $longitude): bool
	{
		$box = $this->bbox($parts);
		if (
			$latitude < $box['minLat']
			|| $latitude > $box['maxLat']
			|| $longitude < $box['minLon']
			|| $longitude > $box['maxLon']
		)
		{
			return false;
		}

		foreach ($parts as $part)
		{
			if ($this->isInsideContour($part, $latitude, $longitude))
			{
				return true;
			}
		}

		return false;
	}

	private function isValidPart(mixed $part): bool
	{
		if (!is_array($part) || !$this->isListOfSize($part, self::MIN_VERTICES, self::MAX_VERTICES))
		{
			return false;
		}

		foreach ($part as $vertex)
		{
			if (!$this->isValidVertex($vertex))
			{
				return false;
			}
		}

		return true;
	}

	private function isValidVertex(mixed $vertex): bool
	{
		if (!is_array($vertex) || !$this->isListOfSize($vertex, 2, 2))
		{
			return false;
		}

		[$latitude, $longitude] = $vertex;

		return
			$this->isCoordinate($latitude, self::LATITUDE_LIMIT)
			&& $this->isCoordinate($longitude, self::LONGITUDE_LIMIT)
		;
	}

	private function isListOfSize(array $items, int $min, int $max): bool
	{
		$count = count($items);

		return array_is_list($items) && $count >= $min && $count <= $max;
	}

	// NAN fails both comparisons, and INF the upper or the lower one.
	private function isCoordinate(mixed $value, int $limit): bool
	{
		return (is_int($value) || is_float($value)) && $value >= -$limit && $value <= $limit;
	}

	/**
	 * A ray from the point to the east crosses the contour an odd number of times when the point is inside.
	 *
	 * @param list<array{float|int, float|int}> $contour
	 */
	private function isInsideContour(array $contour, float $latitude, float $longitude): bool
	{
		$lastKey = array_key_last($contour);
		if ($lastKey === null)
		{
			return false;
		}

		$inside = false;
		[$previousLatitude, $previousLongitude] = $contour[$lastKey];
		foreach ($contour as [$currentLatitude, $currentLongitude])
		{
			if (($previousLatitude > $latitude) !== ($currentLatitude > $latitude))
			{
				$crossingLongitude =
					$previousLongitude
					+ ($latitude - $previousLatitude)
					* ($currentLongitude - $previousLongitude)
					/ ($currentLatitude - $previousLatitude)
				;
				if ($longitude < $crossingLongitude)
				{
					$inside = !$inside;
				}
			}

			$previousLatitude = $currentLatitude;
			$previousLongitude = $currentLongitude;
		}

		return $inside;
	}
}
