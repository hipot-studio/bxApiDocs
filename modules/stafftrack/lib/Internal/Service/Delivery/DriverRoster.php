<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DriverAvailability;

/**
 * Active drivers of the zones for the day panel, including reported absences.
 *
 * @phpstan-type RosterDriver array{
 *     id: int,
 *     name: string,
 *     avatar: string|null,
 *     color: string|null,
 *     zoneTitles: list<string>,
 *     absence?: array{kind: string, dateTo: string},
 * }
 */
class DriverRoster
{
	public function __construct(
		private readonly ZoneRepository $zones = new ZoneRepository(),
		private readonly DriverAvailability $availability = new DriverAvailability(),
		private readonly UserCards $cards = new UserCards(),
		private readonly DriverRepository $drivers = new DriverRepository(),
	)
	{
	}

	/**
	 * @return list<RosterDriver> by name regardless of the case, namesakes by identifier; the titles of the zones of
	 *     a driver in the order of the zones
	 */
	public function listedOn(Date $date): array
	{
		$zoneTitles = [];
		foreach ($this->zones->listAll() as $zone)
		{
			foreach ($zone['driverIds'] as $driverId)
			{
				$zoneTitles[$driverId][] = $zone['title'];
			}
		}

		if ($zoneTitles === [])
		{
			return [];
		}

		$availability = $this->availability->availabilityOn(array_keys($zoneTitles), $date);
		$active = array_diff_key($zoneTitles, $availability['firedIds']);
		if ($active === [])
		{
			return [];
		}

		$driverIds = array_keys($active);
		$cards = $this->cards->get($driverIds);
		$colors = DriverColors::shownOn($driverIds, $this->drivers->listColors($driverIds));

		$roster = [];
		foreach ($active as $driverId => $titles)
		{
			$card = $cards[$driverId] ?? null;
			if ($card === null)
			{
				continue;
			}

			$driver = [
				'id' => $driverId,
				'name' => $card['name'],
				'avatar' => $card['avatar'] === '' ? null : $card['avatar'],
				'color' => $colors[$driverId] ?? null,
				'zoneTitles' => $titles,
			];
			if (isset($availability['absences'][$driverId]))
			{
				$driver['absence'] = $availability['absences'][$driverId];
			}
			$roster[] = $driver;
		}

		usort(
			$roster,
			static fn (array $left, array $right): int
				=> [mb_strtolower($left['name']), $left['id']] <=> [mb_strtolower($right['name']), $right['id']],
		);

		return $roster;
	}
}
