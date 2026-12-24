<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopExclusionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * @phpstan-type ActivityStop array{
 *     stopId: int,
 *     runId: int,
 *     date: Date,
 *     driverId: int|null,
 *     isIssued: bool,
 * }
 * @phpstan-type ActivityExclusion array{
 *     date: Date,
 *     excludedBy: int,
 * }
 */
class ActivityStopProvider
{
	private readonly StopRepository $stopRepository;
	private readonly StopExclusionRepository $exclusionRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->exclusionRepository = new StopExclusionRepository();
	}

	/**
	 * @param list<int> $activityIds
	 * @return array<int, ActivityStop>
	 */
	public function getByActivityIds(array $activityIds): array
	{
		$activityStops = [];
		foreach ($this->stopRepository->listByActivityIds($activityIds) as $activityId => $stop)
		{
			$activityStops[$activityId] = [
				'stopId' => $stop['id'],
				'runId' => $stop['runId'],
				'date' => $stop['deliveryDate'],
				'driverId' => $stop['driverId'],
				'isIssued' => $stop['issueId'] !== null,
			];
		}

		return $activityStops;
	}

	/**
	 * @param list<int> $activityIds
	 * @return array<int, ActivityExclusion>
	 */
	public function getExclusionsByActivityIds(array $activityIds): array
	{
		$exclusions = [];
		foreach ($this->exclusionRepository->getByActivityIds($activityIds) as $activityId => $exclusion)
		{
			$exclusions[$activityId] = [
				'date' => $exclusion['date'],
				'excludedBy' => $exclusion['createdBy'],
			];
		}

		return $exclusions;
	}
}
