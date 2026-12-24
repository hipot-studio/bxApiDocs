<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;

/**
 * The bases of the zones, the start of a driver and the bases of a stop (design 10.3, PRD «База» SC-002, SC-007).
 * A base «Не учитывается» takes part in none of them: its zones are as without a base.
 *
 * @phpstan-import-type StoredBase from BaseRepository
 * @phpstan-import-type PlanBase from PlanInput
 */
final class BaseRules
{
	/**
	 * The only base of the portal serves every zone; of two and more a zone has the one it is bound to.
	 *
	 * @param array<int, StoredBase> $bases the bases of the portal by id
	 * @param array<int, ?int> $boundBaseIdByZone the base a zone is bound to by zone id, null — none
	 * @return array<int, ?int> the base of a zone by zone id, null — none
	 */
	public static function zoneBases(array $bases, array $boundBaseIdByZone): array
	{
		$only = count($bases) === 1 ? (int)array_key_first($bases) : null;
		$zoneBases = [];
		foreach ($boundBaseIdByZone as $zoneId => $boundId)
		{
			$baseId = $only ?? $boundId;
			$base = $baseId === null ? null : ($bases[$baseId] ?? null);
			$zoneBases[$zoneId] = $base === null || $base['mode'] === BaseMode::Ignored ? null : $base['id'];
		}

		return $zoneBases;
	}

	/**
	 * The start of a driver before the issue (SC-002): the only base he may start from; of several, the base of the
	 * zones where he is the only driver, when it is one.
	 *
	 * @param array<int, list<int>> $driversByZone the drivers of a zone by zone id, in the order of the zones
	 * @param array<int, ?int> $zoneBases {@see self::zoneBases()}
	 * @param array<int, StoredBase> $bases
	 * @return int|null the id of the base, null — «Без базы»
	 */
	public static function defaultStart(int $driverId, array $driversByZone, array $zoneBases, array $bases): ?int
	{
		$admissible = self::admissible($driverId, $driversByZone, $zoneBases, $bases);
		if (count($admissible) === 1)
		{
			return $admissible[0];
		}

		$alone = [];
		foreach ($driversByZone as $zoneId => $driverIds)
		{
			$baseId = $zoneBases[$zoneId] ?? null;
			if ($driverIds === [$driverId] && $baseId !== null && in_array($baseId, $admissible, true))
			{
				$alone[$baseId] = $baseId;
			}
		}

		return count($alone) === 1 ? (int)array_key_first($alone) : null;
	}

	/**
	 * The bases a driver may start from, for the choice at the issue: the bases of his zones in their order, then
	 * the other bases the drivers start from, by id. «Без базы» is the choice of the page.
	 *
	 * @param array<int, list<int>> $driversByZone
	 * @param array<int, ?int> $zoneBases
	 * @param array<int, StoredBase> $bases
	 * @return list<int> the ids of the bases
	 */
	public static function startOptions(int $driverId, array $driversByZone, array $zoneBases, array $bases): array
	{
		$options = self::basesOfDriverZones($driverId, $driversByZone, $zoneBases, $bases);
		foreach (self::candidates($bases) as $baseId)
		{
			if (!in_array($baseId, $options, true))
			{
				$options[] = $baseId;
			}
		}

		return $options;
	}

	/**
	 * The bases the goods of a stop may come from: of the zones of its point, the ones of the driver when the point
	 * lies in any of them, otherwise all.
	 *
	 * @param list<int> $zoneIdsOfPoint the zones the point of the stop lies in, in their order
	 * @param list<int> $driverZoneIds the zones of the driver of the stop
	 * @param array<int, ?int> $zoneBases {@see self::zoneBases()}
	 * @param array<int, StoredBase> $bases
	 * @return list<?PlanBase> the base of each zone in the order of the zones, null for a zone without one; none for
	 *     a point outside the zones
	 */
	public static function stopBases(array $zoneIdsOfPoint, array $driverZoneIds, array $zoneBases, array $bases): array
	{
		$ofDriver = array_values(array_filter(
			$zoneIdsOfPoint,
			static fn(int $zoneId): bool => in_array($zoneId, $driverZoneIds, true),
		));

		$stopBases = [];
		foreach ($ofDriver === [] ? $zoneIdsOfPoint : $ofDriver as $zoneId)
		{
			$baseId = $zoneBases[$zoneId] ?? null;
			$base = $baseId === null ? null : ($bases[$baseId] ?? null);
			$stopBases[] = $base === null ? null : self::planBase($base);
		}

		return $stopBases;
	}

	/**
	 * @param StoredBase $base
	 * @return PlanBase
	 */
	public static function planBase(array $base): array
	{
		return [
			'id' => $base['id'],
			'key' => PlaceKey::of($base['latitude'], $base['longitude']),
			'finish' => $base['mode']->isFinish(),
		];
	}

	/**
	 * The bases a driver may start from: the bases of his zones the drivers start from; of a driver without zones
	 * every such base of the portal.
	 *
	 * @param array<int, list<int>> $driversByZone
	 * @param array<int, ?int> $zoneBases
	 * @param array<int, StoredBase> $bases
	 * @return list<int>
	 */
	private static function admissible(int $driverId, array $driversByZone, array $zoneBases, array $bases): array
	{
		$hasZones = false;
		foreach ($driversByZone as $driverIds)
		{
			$hasZones = $hasZones || in_array($driverId, $driverIds, true);
		}

		return $hasZones
			? self::basesOfDriverZones($driverId, $driversByZone, $zoneBases, $bases)
			: self::candidates($bases)
		;
	}

	/**
	 * @param array<int, list<int>> $driversByZone
	 * @param array<int, ?int> $zoneBases
	 * @param array<int, StoredBase> $bases
	 * @return list<int> the bases of the zones of the driver the drivers start from, each once, in the order of the
	 *     zones
	 */
	private static function basesOfDriverZones(
		int $driverId,
		array $driversByZone,
		array $zoneBases,
		array $bases,
	): array
	{
		$candidates = self::candidates($bases);
		$result = [];
		foreach ($driversByZone as $zoneId => $driverIds)
		{
			$baseId = $zoneBases[$zoneId] ?? null;
			if (
				$baseId !== null
				&& in_array($driverId, $driverIds, true)
				&& in_array($baseId, $candidates, true)
				&& !in_array($baseId, $result, true)
			)
			{
				$result[] = $baseId;
			}
		}

		return $result;
	}

	/**
	 * @param array<int, StoredBase> $bases
	 * @return list<int> the bases the drivers start from, by id
	 */
	private static function candidates(array $bases): array
	{
		$ids = [];
		foreach ($bases as $base)
		{
			if ($base['mode']->isStart())
			{
				$ids[] = $base['id'];
			}
		}
		sort($ids);

		return $ids;
	}
}
