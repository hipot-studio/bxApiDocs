<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ORM\Data\Result;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\Json;
use Bitrix\StaffTrack\Internal\Model\Delivery\ZoneDriverTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\ZoneTable;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * Zones with their drivers. The bounding box of the parts is stored beside them, so a consumer that places
 * a point checks the box first and runs {@see ZoneGeometry::contains()} only for the zones it may fall in.
 *
 * The repository neither validates nor opens a transaction: both belong to the command that writes. A zone whose
 * stored parts do not decode is left out of the reads and logged, so one damaged row does not break every reader.
 *
 * @phpstan-type StoredZone array{
 *     id: int,
 *     title: string,
 *     color: string,
 *     parts: array,
 *     bbox: array{minLat: float, maxLat: float, minLon: float, maxLon: float},
 *     driverIds: list<int>,
 * }
 */
class ZoneRepository
{
	private const MODULE_ID = 'stafftrack';
	/** The zones whose drivers one query reads. */
	private const DRIVER_READ_CHUNK = 500;

	public function __construct(private readonly ZoneGeometry $geometry = new ZoneGeometry())
	{
	}

	/**
	 * Every zone by identifier, with its drivers in the order they were added.
	 *
	 * @return list<StoredZone>
	 */
	public function listAll(): array
	{
		return array_values($this->read(null));
	}

	/**
	 * @return StoredZone|null
	 */
	public function get(int $id): ?array
	{
		return $this->read($id)[$id] ?? null;
	}

	/**
	 * Adds a zone when the identifier is null, otherwise replaces its fields. The drivers replace the stored
	 * ones and keep the given order.
	 *
	 * @param array{
	 *     title: string,
	 *     color: string,
	 *     parts: list<list<array{float|int, float|int}>>,
	 *     createdBy: int,
	 * } $fields valid parts; the author is written only when the zone is added
	 * @param int[] $driverIds unique
	 * @return int identifier of the zone
	 * @throws PersistenceException
	 */
	public function save(?int $id, array $fields, array $driverIds): int
	{
		$bbox = $this->geometry->bbox($fields['parts']);
		$row = [
			'TITLE' => $fields['title'],
			'COLOR' => $fields['color'],
			'PARTS' => Json::encode($fields['parts']),
			'MIN_LAT' => $bbox['minLat'],
			'MAX_LAT' => $bbox['maxLat'],
			'MIN_LON' => $bbox['minLon'],
			'MAX_LON' => $bbox['maxLon'],
		];

		if ($id === null)
		{
			$row['CREATED_BY'] = $fields['createdBy'];
			$addResult = ZoneTable::add($row);
			$this->check($addResult, 'add the zone');
			$id = (int)$addResult->getId();
		}
		else
		{
			$row['DATE_UPDATE'] = new DateTime();
			$this->check(ZoneTable::update($id, $row), 'update the zone ' . $id);
		}

		$this->replaceDrivers($id, $driverIds);

		return $id;
	}

	/**
	 * Removes the zone with its drivers; a zone that is not stored is no error. The zone is not read first, so one
	 * whose parts do not decode is removed as well.
	 *
	 * @throws PersistenceException
	 */
	public function delete(int $id): void
	{
		$this->replaceDrivers($id, []);
		$this->check(ZoneTable::delete($id), 'delete the zone ' . $id);
	}

	/**
	 * @param int[] $driverIds
	 * @throws PersistenceException
	 */
	private function replaceDrivers(int $zoneId, array $driverIds): void
	{
		$storedRows = ZoneDriverTable::query()
			->setSelect(['ID'])
			->where('ZONE_ID', $zoneId)
			->fetchAll()
		;

		foreach ($storedRows as $storedRow)
		{
			$this->check(ZoneDriverTable::delete((int)$storedRow['ID']), 'remove a driver of the zone ' . $zoneId);
		}

		foreach (array_values($driverIds) as $sort => $driverId)
		{
			$this->check(
				ZoneDriverTable::add(['ZONE_ID' => $zoneId, 'USER_ID' => $driverId, 'SORT' => $sort]),
				'add a driver to the zone ' . $zoneId,
			);
		}
	}

	/**
	 * The zones first, then the drivers of those whose parts decode, so the parts are not repeated in every row of
	 * a driver.
	 *
	 * @return array<int, StoredZone> zone id => zone, by identifier
	 */
	private function read(?int $id): array
	{
		$query = ZoneTable::query()
			->setSelect(['ID', 'TITLE', 'COLOR', 'PARTS', 'MIN_LAT', 'MAX_LAT', 'MIN_LON', 'MAX_LON'])
			->setOrder(['ID' => 'ASC'])
		;

		if ($id !== null)
		{
			$query->where('ID', $id);
		}

		/** @var array<int, StoredZone> $zones */
		$zones = [];
		$rows = $query->exec();
		while ($row = $rows->fetch())
		{
			$zoneId = (int)$row['ID'];
			$parts = $this->decodeParts($zoneId, (string)$row['PARTS']);
			if ($parts === null)
			{
				continue;
			}

			$zones[$zoneId] = [
				'id' => $zoneId,
				'title' => (string)$row['TITLE'],
				'color' => (string)$row['COLOR'],
				'parts' => $parts,
				'bbox' => [
					'minLat' => (float)$row['MIN_LAT'],
					'maxLat' => (float)$row['MAX_LAT'],
					'minLon' => (float)$row['MIN_LON'],
					'maxLon' => (float)$row['MAX_LON'],
				],
				'driverIds' => [],
			];
		}

		foreach (array_chunk(array_keys($zones), self::DRIVER_READ_CHUNK) as $zoneIds)
		{
			$driverRows = ZoneDriverTable::query()
				->setSelect(['ZONE_ID', 'USER_ID'])
				->whereIn('ZONE_ID', $zoneIds)
				->setOrder(['ZONE_ID' => 'ASC', 'SORT' => 'ASC', 'ID' => 'ASC'])
				->exec()
			;
			while ($driverRow = $driverRows->fetch())
			{
				$zoneId = (int)$driverRow['ZONE_ID'];
				if (isset($zones[$zoneId]))
				{
					$zones[$zoneId]['driverIds'][] = (int)$driverRow['USER_ID'];
				}
			}
		}

		return $zones;
	}

	/**
	 * @return array|null null, logged, when the stored parts do not decode to an array
	 */
	private function decodeParts(int $zoneId, string $json): ?array
	{
		$reason = null;
		try
		{
			$parts = Json::decode($json);
		}
		catch (ArgumentException $exception)
		{
			$parts = null;
			$reason = $exception->getMessage();
		}

		if (is_array($parts))
		{
			return $parts;
		}

		AddMessage2Log(
			'ZoneRepository: the zone ' . $zoneId . ' is skipped, its parts do not decode to an array: '
			. ($reason ?? get_debug_type($parts)),
			self::MODULE_ID,
		);

		return null;
	}

	/**
	 * @throws PersistenceException
	 */
	private function check(Result $result, string $action): void
	{
		if (!$result->isSuccess())
		{
			throw new PersistenceException(
				'Cannot ' . $action . ': ' . implode('; ', $result->getErrorMessages()),
				errors: $result->getErrors(),
			);
		}
	}
}
