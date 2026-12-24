<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\StaffTrack\Internal\Repository\Delivery\BaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;

/**
 * The bases of the routes of a date by {@see BaseRules}: the start of a driver before the issue and the bases the
 * goods of a stop may come from. The bases of a stop depend on its driver, so the distribution and the choice of a
 * driver ask them for each candidate.
 *
 * @phpstan-import-type StoredBase from BaseRepository
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-import-type PlanBase from PlanInput
 * @phpstan-type RoutedBase array{mode: BaseMode, title: string, address: ?string, latitude: float, longitude: float}
 */
final class DayBaseFacts
{
	/** @var array<int, list<int>> */
	private array $driverZoneIds = [];
	/** @var array<int, array<int, list<?PlanBase>>> by driver and stop */
	private array $stopBases = [];

	/**
	 * @param array<int, StoredBase> $bases the bases of the portal by id
	 * @param array<int, list<int>> $driversByZone the drivers of a zone by zone id, in the order of the zones
	 * @param array<int, ?int> $zoneBases {@see BaseRules::zoneBases()}
	 * @param array<int, list<int>> $zoneIdsByStop the zones the point of a stop lies in, by stop id
	 */
	public function __construct(
		private readonly array $bases,
		private readonly array $driversByZone,
		private readonly array $zoneBases,
		private readonly array $zoneIdsByStop,
		public readonly string $stamp = '',
	)
	{
	}

	/**
	 * @return array<int, StoredBase> by id
	 */
	public function bases(): array
	{
		return $this->bases;
	}

	/**
	 * @return PlanBase|null the base the route of the driver starts from before the issue; null — «Без базы»
	 */
	public function start(int $driverId): ?array
	{
		$baseId = BaseRules::defaultStart($driverId, $this->driversByZone, $this->zoneBases, $this->bases);

		return $baseId === null ? null : BaseRules::planBase($this->bases[$baseId]);
	}

	/**
	 * @return list<int> {@see BaseRules::startOptions()}
	 */
	public function startOptions(int $driverId): array
	{
		return BaseRules::startOptions($driverId, $this->driversByZone, $this->zoneBases, $this->bases);
	}

	/**
	 * @return list<?PlanBase> {@see BaseRules::stopBases()}; none for a stop the date does not have
	 */
	public function stopBases(int $stopId, int $driverId): array
	{
		return $this->stopBases[$driverId][$stopId] ??= BaseRules::stopBases(
			$this->zoneIdsByStop[$stopId] ?? [],
			$this->driverZoneIds[$driverId] ??= $this->zonesOf($driverId),
			$this->zoneBases,
			$this->bases,
		);
	}

	/**
	 * A base of a plan as its route has it: the one the route was issued with — as it was then, another one — as it
	 * is now. A base gone since and not in the snapshot keeps the place of the plan without a title.
	 *
	 * @param PlanBase $base
	 * @param list<RouteBaseRow> $snapshot the rows of the issue of the route
	 * @return RoutedBase
	 */
	public function routedBase(array $base, array $snapshot): array
	{
		$data = $this->bases[$base['id']] ?? null;
		foreach ($snapshot as $issued)
		{
			if (
				$issued['baseId'] === $base['id']
				&& PlaceKey::of($issued['latitude'], $issued['longitude']) === $base['key']
			)
			{
				$data = $issued;

				break;
			}
		}

		[$latitude, $longitude] = $data === null
			? (PlaceKey::coordinates($base['key']) ?? [0.0, 0.0])
			: [$data['latitude'], $data['longitude']]
		;

		return [
			'mode' => $data['mode'] ?? ($base['finish'] ? BaseMode::StartFinish : BaseMode::Start),
			'title' => $data['title'] ?? '',
			'address' => $data['address'] ?? null,
			'latitude' => $latitude,
			'longitude' => $longitude,
		];
	}

	/**
	 * @return list<int>
	 */
	private function zonesOf(int $driverId): array
	{
		return array_keys(array_filter(
			$this->driversByZone,
			static fn (array $driverIds): bool => in_array($driverId, $driverIds, true),
		));
	}
}
