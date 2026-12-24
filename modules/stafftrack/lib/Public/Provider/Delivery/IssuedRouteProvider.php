<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteFixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;

/**
 * The route of a driver of a date as it was issued, for the sheet and the workplace of the driver (task 790722): the
 * bases of its snapshot as they were at the issue, whatever they are now (AC-010, AC-033), and its issued stops in
 * the order of the sheet. Routes issued without a routing snapshot have no saved route.
 *
 * @phpstan-import-type BaseRow from DayRoutingProvider
 */
class IssuedRouteProvider
{
	/**
	 * @return array{bases: list<BaseRow>, stopIds: list<int>}|null
	 */
	public function get(Date $date, int $driverId): ?array
	{
		$run = (new RunRepository())->findShared($date);
		if ($run === null || !isset((new RouteFixRepository())->listByRun($run['id'])[$driverId]))
		{
			return null;
		}

		$stops = array_values(array_filter(
			(new StopRepository())->listByRun($run['id']),
			static fn (array $stop): bool => $stop['driverId'] === $driverId && $stop['issueId'] !== null,
		));
		usort(
			$stops,
			static fn (array $a, array $b): int => [$a['issuedNumber'] ?? PHP_INT_MAX, $a['id']]
				<=> [$b['issuedNumber'] ?? PHP_INT_MAX, $b['id']],
		);

		return [
			'bases' => array_map(
				DayRoutingProvider::issuedBaseRow(...),
				(new RouteBaseRepository())->listByRunDriver($run['id'], $driverId),
			),
			'stopIds' => array_column($stops, 'id'),
		];
	}
}
