<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\CandidatePool;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DistributionScope;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Public\Command\Delivery\Distribute;

/**
 * What the dialog of a distribution shows before it runs: the stops of both scopes, the stops that stay as they are,
 * for each scope the candidates of its stops whose order of the visits is set by hand, which a goal building routes
 * rebuilds, the working day of the portal the goals building routes take and the goal the user distributed with
 * last. The zones and the absences of the date are read here and in the distribution only.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type DistributionInput from DistributionInputReader
 * @phpstan-import-type DistributionParams from DistributionSettingsRepository
 * @phpstan-type NamedDriver array{id: int, name: string}
 * @phpstan-type ScopePreview array{count: int, manualOrderDrivers: list<NamedDriver>}
 * @phpstan-type DistributionPreview array{
 *     scopes: array{new: ScopePreview, all: ScopePreview},
 *     kept: array{pinned: int, issued: int, distributed: int},
 *     params: DistributionParams,
 *     lastGoal: string,
 * }
 */
class DistributionPreviewProvider
{
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * Returns the counts of the dialog of a distribution of the shared runs of a date.
	 *
	 * @return Result data {@see DistributionPreview}, the drivers in the order of the drivers; errors
	 *     {@see DeliveryErrorCode::RUN_NOT_FOUND}, {@see DeliveryErrorCode::DATE_PAST}
	 */
	public function get(int $runId): Result
	{
		$result = new Result();

		$run = (new RunRepository())->get($runId);
		if ($run === null || $run['authorId'] !== RunRepository::SHARED_AUTHOR_ID)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if ($run['date']->format(self::DATE_FORMAT) < $this->today()->format(self::DATE_FORMAT))
		{
			return $result->addError(new Error('The date is past', DeliveryErrorCode::DATE_PAST));
		}

		$input = $this->readInput($runId, $run['date']);
		$stops = DayPlanInputReader::withoutUnavailableUnassignedStops($input['stops'], $input['inactiveActivityIds']);
		$manualOrderDriverIds = $this->manualOrderDriverIds($stops, $input['deletedActivityIds']);

		$counts = [];
		$driverIdsByScope = [];
		foreach ([DistributionScope::NEW, DistributionScope::ALL] as $scope)
		{
			$split = (new DistributionScope())->split(
				$stops,
				$input['deletedActivityIds'],
				$input['pool'],
				$scope,
			);
			$counts = $split['counts'];
			$driverIdsByScope[$scope] = array_values(array_filter(
				$this->candidateDriverIds($split['scope'], $input['pool']),
				static fn (int $driverId): bool => isset($manualOrderDriverIds[$driverId]),
			));
		}

		$cards = $this->userCards()->get(array_merge(...array_values($driverIdsByScope)));
		$scopes = [];
		foreach ($driverIdsByScope as $scope => $driverIds)
		{
			$scopes[$scope] = [
				'count' => $counts[$scope],
				'manualOrderDrivers' => array_map(
					static fn (int $driverId): array => ['id' => $driverId, 'name' => $cards[$driverId]['name'] ?? ''],
					$driverIds,
				),
			];
		}

		$settings = $this->settings();
		$lastGoal = $settings->lastGoal($this->userId);
		if (!in_array($lastGoal, Distribute::GOALS, true))
		{
			$lastGoal = DistributionSettingsRepository::DEFAULT_GOAL;
		}

		return $result->setData([
			'scopes' => $scopes,
			'kept' => [
				'pinned' => $counts['pinned'],
				'issued' => $counts['issued'],
				'distributed' => $counts['distributed'],
			],
			'params' => $settings->params(),
			'lastGoal' => $lastGoal,
		]);
	}

	/**
	 * @return DistributionInput
	 */
	protected function readInput(int $runId, Date $date): array
	{
		return (new DistributionInputReader($this->activitySource(), dispatcherId: $this->userId))->read($runId, $date);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	protected function settings(): DistributionSettingsRepository
	{
		return new DistributionSettingsRepository();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	/**
	 * @param list<StoredStop> $stops
	 * @param array<int, true> $deletedActivityIds
	 * @return array<int, true> the drivers with a place given by hand on a stop that is not issued
	 */
	private function manualOrderDriverIds(array $stops, array $deletedActivityIds): array
	{
		$driverIds = [];
		foreach ($stops as $stop)
		{
			$activityId = $stop['visitId'];
			if (
				$stop['driverId'] !== null
				&& $stop['sortSource'] === StopRepository::SORT_SOURCE_MANUAL
				&& $stop['issueId'] === null
				&& ($activityId === null || !isset($deletedActivityIds[$activityId]))
			)
			{
				$driverIds[$stop['driverId']] = true;
			}
		}

		return $driverIds;
	}

	/**
	 * @param list<StoredStop> $scope
	 * @return list<int> in the order of the drivers
	 */
	private function candidateDriverIds(array $scope, CandidatePool $pool): array
	{
		$candidates = [];
		foreach ($scope as $stop)
		{
			$candidates += array_fill_keys($pool->forPoint($stop['latitude'], $stop['longitude'])['driverIds'], true);
		}

		return array_values(array_filter(
			$pool->orderedDriverIds(),
			static fn (int $driverId): bool => isset($candidates[$driverId]),
		));
	}
}
