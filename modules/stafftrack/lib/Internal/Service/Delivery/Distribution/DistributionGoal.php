<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Distribution;

use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * A goal of the distribution: places the stops of the scope among the candidates of their points.
 *
 * @phpstan-import-type StoredStop from StopRepository
 */
interface DistributionGoal
{
	/**
	 * Places the stops of the scope one by one in the given order. The same input gives the same plan.
	 *
	 * @param list<StoredStop> $scope in the order of placing, as {@see DistributionScope::split()} gives it
	 * @param list<StoredStop> $fixed the other stops of the date, they stay with their drivers and load them
	 */
	public function place(array $scope, array $fixed, CandidatePool $pool): DistributionPlan;
}
