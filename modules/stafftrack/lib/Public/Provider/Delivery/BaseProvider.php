<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;

/**
 * The bases of the portal the zones send their drivers from, each with the zones that start from it. The only base
 * of the portal serves every zone, so it tells all of them; with two bases or more a zone starts from the one it is
 * bound to.
 *
 * @phpstan-import-type StoredBase from BaseRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type BaseItem array{
 *     id: int,
 *     title: string,
 *     address: ?string,
 *     latitude: float,
 *     longitude: float,
 *     mode: 'N'|'S'|'F',
 *     zoneIds: list<int>,
 *     allZones: bool,
 * }
 */
class BaseProvider
{
	/**
	 * @param ?int $userId the user whose time zone tells today; none — the current user
	 */
	public function __construct(private readonly ?int $userId = null)
	{
	}

	/**
	 * @return list<BaseItem> by identifier
	 */
	public function list(): array
	{
		return $this->present($this->baseRepository()->listAll());
	}

	/**
	 * @return BaseItem|null
	 */
	public function get(int $id): ?array
	{
		$bases = $this->baseRepository()->listAll();
		if (!isset($bases[$id]))
		{
			return null;
		}

		foreach ($this->present($bases) as $item)
		{
			if ($item['id'] === $id)
			{
				return $item;
			}
		}

		return null;
	}

	/**
	 * What the deletion of the base touches: the open routes that start from it and the dates the plan of its zones
	 * is not issued on.
	 *
	 * @return array{routes: int, dates: int}|null null when there is no such base
	 */
	public function deleteCheck(int $id): ?array
	{
		$bases = $this->baseRepository()->listAll();
		if (!isset($bases[$id]))
		{
			return null;
		}

		$today = $this->today();
		$driverIds = [];
		foreach ($this->zoneRepository()->listAll() as $zone)
		{
			if (count($bases) === 1 || $zone['baseId'] === $id)
			{
				array_push($driverIds, ...$zone['driverIds']);
			}
		}

		return [
			'routes' => $this->routeBaseRepository()->countOpenRoutes($id, $today),
			'dates' => $this->stopRepository()->countDatesWithUnissued($driverIds, $today),
		];
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function baseRepository(): BaseRepository
	{
		return new BaseRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function routeBaseRepository(): RouteBaseRepository
	{
		return new RouteBaseRepository();
	}

	protected function stopRepository(): StopRepository
	{
		return new StopRepository();
	}

	/**
	 * @param array<int, StoredBase> $bases
	 * @return list<BaseItem>
	 */
	private function present(array $bases): array
	{
		$zones = $this->zoneRepository()->listAll();
		$allZoneIds = array_map(static fn (array $zone): int => $zone['id'], $zones);
		$isSingle = count($bases) === 1;

		$items = [];
		foreach ($bases as $base)
		{
			$items[] = [
				'id' => $base['id'],
				'title' => $base['title'],
				'address' => $base['address'],
				'latitude' => $base['latitude'],
				'longitude' => $base['longitude'],
				'mode' => $base['mode']->value,
				'zoneIds' => $isSingle ? $allZoneIds : $this->zoneIdsOf($base['id'], $zones),
				'allZones' => $isSingle,
			];
		}

		return $items;
	}

	/**
	 * @param list<StoredZone> $zones
	 * @return list<int>
	 */
	private function zoneIdsOf(int $baseId, array $zones): array
	{
		$ids = [];
		foreach ($zones as $zone)
		{
			if ($zone['baseId'] === $baseId)
			{
				$ids[] = $zone['id'];
			}
		}

		return $ids;
	}
}
