<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryFieldsSource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\FixtureFieldsSource;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * The registry of the deliveries section: the clients with delivery fields whose CRM client the user can read,
 * each with the zones its point falls in. A client whose address was not found is listed without zones.
 *
 * @phpstan-import-type DeliveryFields from DeliveryFieldsSource
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type Client array{
 *     key: string,
 *     type: 'company'|'contact',
 *     id: int,
 *     name: string,
 *     address: string,
 *     latitude: ?float,
 *     longitude: ?float,
 *     days: list<int>,
 *     windowFrom: ?int,
 *     windowTo: ?int,
 *     zoneIds: list<int>,
 * }
 */
class RegistryProvider
{
	private readonly ZoneGeometry $geometry;

	public function __construct(protected readonly int $userId)
	{
		$this->geometry = new ZoneGeometry();
	}

	/**
	 * Returns the clients in the order of the delivery fields source; `key` is `<type>:<id>`, the zones go by
	 * identifier.
	 *
	 * @return list<Client>
	 */
	public function list(): array
	{
		$records = $this->source()->getAll();
		if ($records === [])
		{
			return [];
		}

		$names = $this->readNames($records);
		$readableRecords = array_values(array_filter(
			$records,
			static fn (array $record): bool => isset($names[$record['clientType']][$record['clientId']]),
		));
		$zones = $this->hasPoint($readableRecords) ? $this->zoneRepository()->listAll() : [];

		$clients = [];
		foreach ($readableRecords as $record)
		{
			$clients[] = [
				'key' => $record['clientType'] . ':' . $record['clientId'],
				'type' => $record['clientType'],
				'id' => $record['clientId'],
				'name' => $names[$record['clientType']][$record['clientId']],
				'address' => $record['address'],
				'latitude' => $record['latitude'],
				'longitude' => $record['longitude'],
				'days' => $record['days'],
				'windowFrom' => $record['windowFrom'],
				'windowTo' => $record['windowTo'],
				'zoneIds' => $this->zoneIdsOf($record, $zones),
			];
		}

		return $clients;
	}

	protected function source(): DeliveryFieldsSource
	{
		return new FixtureFieldsSource();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository($this->geometry);
	}

	/**
	 * @param list<DeliveryFields> $records
	 * @return array<string, array<int, string>> client type => client id => name of the clients the user can read
	 */
	private function readNames(array $records): array
	{
		$idsByType = [];
		foreach ($records as $record)
		{
			$idsByType[$record['clientType']][] = $record['clientId'];
		}

		$names = [];
		foreach ($idsByType as $type => $ids)
		{
			$names[$type] = $this->clientReader()->names($this->userId, $type, array_values(array_unique($ids)));
		}

		return $names;
	}

	/**
	 * @param list<DeliveryFields> $records
	 */
	private function hasPoint(array $records): bool
	{
		foreach ($records as $record)
		{
			if ($record['latitude'] !== null && $record['longitude'] !== null)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * The stored box of a zone is checked first, the parts only for the zones the point may fall in.
	 *
	 * @param DeliveryFields $record
	 * @param list<StoredZone> $zones
	 * @return list<int>
	 */
	private function zoneIdsOf(array $record, array $zones): array
	{
		$latitude = $record['latitude'];
		$longitude = $record['longitude'];
		if ($latitude === null || $longitude === null)
		{
			return [];
		}

		$zoneIds = [];
		foreach ($zones as $zone)
		{
			$box = $zone['bbox'];
			/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
			$parts = $zone['parts'];
			if (
				$latitude >= $box['minLat']
				&& $latitude <= $box['maxLat']
				&& $longitude >= $box['minLon']
				&& $longitude <= $box['maxLon']
				&& $this->geometry->contains($parts, $latitude, $longitude)
			)
			{
				$zoneIds[] = $zone['id'];
			}
		}

		return $zoneIds;
	}
}
