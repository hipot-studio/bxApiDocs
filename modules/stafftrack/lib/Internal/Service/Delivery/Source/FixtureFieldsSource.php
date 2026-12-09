<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Source;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Web\Json;

/**
 * Delivery fields of the stand: a JSON list of client records in a module option, written by the seed of the
 * stand. The fields of CRM take its place behind the same interface.
 *
 * @phpstan-import-type DeliveryFields from DeliveryFieldsSource
 */
class FixtureFieldsSource implements DeliveryFieldsSource
{
	public const MODULE_ID = 'stafftrack';
	public const OPTION_NAME = 'deliveries_fields_fixture';

	private const CLIENT_TYPES = ['company', 'contact'];
	private const FIRST_DAY = 1;
	private const LAST_DAY = 7;
	private const MINUTES_IN_DAY = 1440;
	private const LATITUDE_LIMIT = 90;
	private const LONGITUDE_LIMIT = 180;

	/**
	 * Returns the client records of the option; an option that is not set or is broken gives none.
	 *
	 * @return list<DeliveryFields>
	 */
	public function getAll(): array
	{
		return $this->parse($this->readFixture());
	}

	/**
	 * Reads the client records of a fixture: {clientType, clientId, address, latitude?, longitude?, days?,
	 * windowFrom?, windowTo?}. A record without a client, of another client type or without an address is
	 * skipped; a JSON that is broken or is not a list gives no records.
	 *
	 * @param string $json
	 * @return list<DeliveryFields>
	 */
	public function parse(string $json): array
	{
		$clients = [];
		foreach ($this->decodeList($json) as $entry)
		{
			$client = is_array($entry) ? $this->readClient($entry) : null;
			if ($client !== null)
			{
				$clients[] = $client;
			}
		}

		return $clients;
	}

	protected function readFixture(): string
	{
		return Option::get(self::MODULE_ID, self::OPTION_NAME, '');
	}

	private function decodeList(string $json): array
	{
		if (trim($json) === '')
		{
			return [];
		}

		try
		{
			$decoded = Json::decode($json);
		}
		catch (ArgumentException)
		{
			return [];
		}

		return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
	}

	/**
	 * @return DeliveryFields|null
	 */
	private function readClient(array $entry): ?array
	{
		$clientType = $entry['clientType'] ?? null;
		$clientId = $entry['clientId'] ?? null;
		$address = is_string($entry['address'] ?? null) ? trim($entry['address']) : '';
		if (
			!in_array($clientType, self::CLIENT_TYPES, true)
			|| !is_int($clientId)
			|| $clientId <= 0
			|| $address === ''
		)
		{
			return null;
		}

		$latitude = $this->readCoordinate($entry['latitude'] ?? null, self::LATITUDE_LIMIT);
		$longitude = $this->readCoordinate($entry['longitude'] ?? null, self::LONGITUDE_LIMIT);
		$hasPoint = $latitude !== null && $longitude !== null;

		return [
			'clientType' => $clientType,
			'clientId' => $clientId,
			'address' => $address,
			'latitude' => $hasPoint ? $latitude : null,
			'longitude' => $hasPoint ? $longitude : null,
			'days' => $this->readDays($entry['days'] ?? null),
			'windowFrom' => $this->readMinuteOfDay($entry['windowFrom'] ?? null),
			'windowTo' => $this->readMinuteOfDay($entry['windowTo'] ?? null),
		];
	}

	private function readCoordinate(mixed $value, int $limit): ?float
	{
		if ((!is_int($value) && !is_float($value)) || $value < -$limit || $value > $limit)
		{
			return null;
		}

		return (float)$value;
	}

	/**
	 * @return list<int>
	 */
	private function readDays(mixed $value): array
	{
		if (!is_array($value))
		{
			return [];
		}

		$days = array_filter(
			$value,
			static fn (mixed $day): bool => is_int($day) && $day >= self::FIRST_DAY && $day <= self::LAST_DAY,
		);
		$days = array_unique($days);
		sort($days);

		return $days;
	}

	private function readMinuteOfDay(mixed $value): ?int
	{
		return is_int($value) && $value >= 0 && $value <= self::MINUTES_IN_DAY ? $value : null;
	}
}
