<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;

/**
 * Zones of the deliveries section as the client draws them: the parts of the zone and the cards of its drivers
 * in the order they were added. A driver whose user is gone is left out.
 *
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type Zone array{
 *     id: int,
 *     title: string,
 *     color: string,
 *     parts: array,
 *     drivers: list<array{id: int, name: string, avatar: string}>,
 * }
 */
class ZoneProvider
{
	/**
	 * @return list<Zone>
	 */
	public function list(): array
	{
		return $this->present($this->repository()->listAll());
	}

	/**
	 * The zones by title alone, for a list to pick them from: the drivers are not read.
	 *
	 * @return list<array{id: int, title: string}> by identifier
	 */
	public function listTitles(): array
	{
		return array_map(
			static fn (array $zone): array => ['id' => $zone['id'], 'title' => $zone['title']],
			$this->repository()->listAll(),
		);
	}

	/**
	 * @return Zone|null
	 */
	public function get(int $zoneId): ?array
	{
		$zone = $this->repository()->get($zoneId);

		return $zone === null ? null : $this->present([$zone])[0];
	}

	protected function repository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	/**
	 * @param list<StoredZone> $zones
	 * @return list<Zone>
	 */
	private function present(array $zones): array
	{
		$cards = $this->userCards()->get(array_merge([], ...array_column($zones, 'driverIds')));

		$presented = [];
		foreach ($zones as $zone)
		{
			$drivers = [];
			foreach ($zone['driverIds'] as $driverId)
			{
				if (isset($cards[$driverId]))
				{
					$drivers[] = $cards[$driverId];
				}
			}

			$presented[] = [
				'id' => $zone['id'],
				'title' => $zone['title'],
				'color' => $zone['color'],
				'parts' => $zone['parts'],
				'drivers' => $drivers,
			];
		}

		return $presented;
	}
}
