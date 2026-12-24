<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Internal\Model\Office;

/**
 * The version of an office card: an opaque fingerprint of the stored fields a person edits. Photos, the
 * staff, the authors, the dates and the map snapshot are not part of it - they change without an edit
 * of the card.
 *
 * Coordinates are compared in one canonical form both for the fingerprint and for the change of the zone,
 * so a float read back from the storage never differs from itself.
 */
final class OfficeCardVersion
{
	/** About a centimetre, fixed-point and independent of the locale. */
	private const COORD_FORMAT = '%.7F';

	public static function versionOf(Office $office): string
	{
		return self::versionOfCard([
			'TITLE' => $office->getTitle(),
			'LATITUDE' => $office->getLatitude(),
			'LONGITUDE' => $office->getLongitude(),
			'GEO_RADIUS' => $office->getGeoRadius(),
			'ADDRESS' => $office->getAddress(),
			'WORK_TIME_FROM' => $office->getWorkTimeFrom(),
			'WORK_TIME_TO' => $office->getWorkTimeTo(),
			'DESCRIPTION' => $office->getDescription(),
			'OFFICE_MANAGER_ID' => $office->getOfficeManagerId(),
			'WORK_DAYS' => $office->getWorkDays(),
		]);
	}

	/**
	 * The version the card would have once written: it tells whether a card sent again is the one already
	 * stored, and is never compared with the version a caller names.
	 *
	 * @param array $cardFields The fields of the card keyed as the storage keeps them.
	 */
	public static function versionOfCard(array $cardFields): string
	{
		$workTimeFrom = $cardFields['WORK_TIME_FROM'] ?? null;
		$workTimeTo = $cardFields['WORK_TIME_TO'] ?? null;
		// The storage keeps nobody as NULL and the card names nobody by zero.
		$officeManagerId = (int)($cardFields['OFFICE_MANAGER_ID'] ?? 0);

		$parts = [
			(string)($cardFields['TITLE'] ?? ''),
			self::canonicalCoord($cardFields['LATITUDE'] ?? 0),
			self::canonicalCoord($cardFields['LONGITUDE'] ?? 0),
			(string)(int)($cardFields['GEO_RADIUS'] ?? 0),
			(string)($cardFields['ADDRESS'] ?? ''),
			$workTimeFrom === null ? '' : (string)(int)$workTimeFrom,
			$workTimeTo === null ? '' : (string)(int)$workTimeTo,
			(string)($cardFields['DESCRIPTION'] ?? ''),
			$officeManagerId > 0 ? (string)$officeManagerId : '',
		];

		// An office without days keeps the fingerprint it had before the days existed.
		$workDaysMask = (int)($cardFields['WORK_DAYS'] ?? 0);
		if ($workDaysMask > 0)
		{
			$parts[] = (string)$workDaysMask;
		}

		return md5((string)json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}

	/**
	 * The point is moved or the radius is made smaller: someone confirmed inside the old zone may be
	 * outside the new one.
	 */
	public static function isZoneShrunkOrMoved(Office $office, float $latitude, float $longitude, int $geoRadius): bool
	{
		$moved = self::canonicalCoord($office->getLatitude()) !== self::canonicalCoord($latitude)
			|| self::canonicalCoord($office->getLongitude()) !== self::canonicalCoord($longitude)
		;

		return $moved || $geoRadius < (int)$office->getGeoRadius();
	}

	public static function isZoneChanged(Office $office, float $latitude, float $longitude, int $geoRadius): bool
	{
		return self::isZoneShrunkOrMoved($office, $latitude, $longitude, $geoRadius)
			|| $geoRadius !== (int)$office->getGeoRadius()
		;
	}

	public static function isSamePoint(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): bool
	{
		return self::canonicalCoord($latitudeA) === self::canonicalCoord($latitudeB)
			&& self::canonicalCoord($longitudeA) === self::canonicalCoord($longitudeB)
		;
	}

	private static function canonicalCoord(mixed $value): string
	{
		return sprintf(self::COORD_FORMAT, (float)$value);
	}
}
