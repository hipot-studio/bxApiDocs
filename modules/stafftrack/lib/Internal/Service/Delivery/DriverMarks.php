<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\ORM\Fields\CryptoField;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Internal\Entity\StayEvent;
use Bitrix\StaffTrack\Internal\Service\CheckIn\CheckInDayRowsReader;

/**
 * The marks the drivers left on a date, read at once by {@see CheckInDayRowsReader::readMarkerRowsByUsers()}: what
 * a driver marked himself and the stays the tracker entered and left. The reader adds the technical points of the
 * spans the merge of markers looks at; they are no marks and are dropped by the rule the reader selects marker rows
 * by. Without the encryption of the portal there are no marks: nothing decrypts the coordinates of check-ins then.
 */
class DriverMarks
{
	private const DRIVER_BATCH = 200;

	/**
	 * Returns the marks of the drivers with coordinates, in the order of the day.
	 *
	 * @param int[] $driverIds
	 * @param Date $date the local date of the drivers
	 * @return array<int, list<array{lat: float, lon: float}>> driver id => marks; a driver without marks is absent
	 */
	public function read(array $driverIds, Date $date): array
	{
		$driverIds = array_values(array_unique(array_filter(
			array_map('intval', $driverIds),
			static fn (int $id): bool => $id > 0,
		)));
		if ($driverIds === [] || !$this->isCryptoAvailable())
		{
			return [];
		}

		$marks = [];
		foreach ($this->reader()->readMarkerRowsByUsers($driverIds, $date) as $driverId => $rows)
		{
			$driverMarks = [];
			foreach ($rows as $row)
			{
				$mark = $this->markOf($row);
				if ($mark !== null)
				{
					$driverMarks[] = $mark;
				}
			}

			if ($driverMarks !== [])
			{
				$marks[(int)$driverId] = $driverMarks;
			}
		}

		return $marks;
	}

	/**
	 * Calendar search reads one week and one driver batch at a time.
	 * The same date can be yielded again when its drivers span several batches.
	 *
	 * @param array<string, list<int>> $driverIdsByDate
	 * @return \Generator<string, array<int, list<array{lat: float, lon: float}>>>
	 */
	public function readForDates(array $driverIdsByDate): \Generator
	{
		if ($driverIdsByDate === [] || !$this->isCryptoAvailable())
		{
			return;
		}

		$weeks = [];
		foreach ($driverIdsByDate as $date => $driverIds)
		{
			$week = (new Date($date, 'Y-m-d'))->format('o-W');
			foreach ($driverIds as $driverId)
			{
				$weeks[$week][$driverId][$date] = true;
			}
		}

		$reader = $this->reader();
		foreach ($weeks as $datesByDriver)
		{
			foreach (array_chunk($datesByDriver, self::DRIVER_BATCH, true) as $batch)
			{
				$marks = [];
				foreach ($reader->iterateMarkersForDates($batch) as $date => $row)
				{
					$mark = $this->markOf($row);
					if ($mark !== null)
					{
						$marks[$date][(int)$row['USER_ID']][] = $mark;
					}
				}
				yield from $marks;
			}
		}
	}

	protected function reader(): CheckInDayRowsReader
	{
		return new CheckInDayRowsReader();
	}

	protected function isCryptoAvailable(): bool
	{
		return CryptoField::cryptoAvailable();
	}

	/**
	 * @return array{lat: float, lon: float}|null null for a technical point, a web point and a row without coordinates
	 */
	private function markOf(array $row): ?array
	{
		$isMarker =
			(int)($row['SOURCE'] ?? CheckInSource::MOBILE->value) !== CheckInSource::WEB->value
			&& (
				(int)($row['ENTITY_TYPE'] ?? 0) === CheckInType::MANUAL->value
				|| in_array((string)($row['DESCRIPTION'] ?? ''), StayEvent::values(), true)
			)
		;
		$latitude = $row['LATITUDE'] ?? null;
		$longitude = $row['LONGITUDE'] ?? null;
		if (!$isMarker || !is_numeric($latitude) || !is_numeric($longitude))
		{
			return null;
		}

		return ['lat' => (float)$latitude, 'lon' => (float)$longitude];
	}
}
