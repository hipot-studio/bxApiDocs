<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DriverDayOffRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;

/**
 * @phpstan-import-type ExecutorOverride from DistributionSettingsRepository
 * @phpstan-import-type TravelMode from DistributionSettingsRepository
 * @phpstan-import-type WorkSchedule from ExecutorScheduleService
 * @phpstan-type Executor array{
 *     id: int,
 *     name: string,
 *     avatar: string,
 *     override: ExecutorOverride,
 *     dayOffDates: list<string>,
 * }
 * @phpstan-type RouteSettings array{
 *     version: string,
 *     routingMode: value-of<RoutingMode>,
 *     general: array{mode: TravelMode, serviceMinutes: int, reserve: int, schedule: WorkSchedule},
 *     executors: list<Executor>,
 * }
 */
class RouteSettingsProvider
{
	public function __construct(
		private readonly DistributionSettingsRepository $settings = new DistributionSettingsRepository(),
		private readonly ZoneRepository $zones = new ZoneRepository(),
		private readonly UserCards $users = new UserCards(),
		private readonly ExecutorScheduleService $schedules = new ExecutorScheduleService(),
		private readonly DriverDayOffRepository $dayOffs = new DriverDayOffRepository(),
	)
	{
	}

	/**
	 * @return RouteSettings `dayOffDates` of an executor — the dates `Y-m-d` he does not work from today of the user
	 *     on, going up
	 */
	public function get(Date $date): array
	{
		$settings = $this->settings->cachedExecutorSettingsSnapshot();
		$routeParams = $settings['params'];
		$byDriver = $settings['executors'];
		$executorIds = $this->executorIds();
		$dayOffDates = $executorIds === [] ? [] : $this->dayOffs->listFrom($this->today(), $executorIds);
		$executors = [];
		foreach ($this->users->get($executorIds) as $id => $card)
		{
			$executors[] = $card + [
				'override' => $byDriver[$id] ?? [],
				'dayOffDates' => $dayOffDates[$id] ?? [],
			];
		}

		usort(
			$executors,
			static fn(array $a, array $b): int
				=> [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']],
		);

		return [
			'version' => $settings['version'],
			'routingMode' => (new RoutingModeProvider())->mode()->value,
			'general' => [
				'mode' => $settings['mode'],
				'serviceMinutes' => $routeParams['serviceMinutes'],
				'reserve' => $routeParams['reserve'],
				'schedule' => $this->schedules->forCompany($date),
			],
			'executors' => $executors,
		];
	}

	/** @return WorkSchedule|null */
	public function executorSchedule(int $driverId, Date $date): ?array
	{
		if (!in_array($driverId, $this->executorIds(), true))
		{
			return null;
		}

		return $this->schedules->forViewer($driverId, $date);
	}

	/** @return list<int> */
	public function executorIds(): array
	{
		$ids = [];
		foreach ($this->zones->listAll() as $zone)
		{
			foreach ($zone['driverIds'] as $id)
			{
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset());
	}
}
