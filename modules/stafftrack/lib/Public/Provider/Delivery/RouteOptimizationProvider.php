<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\OptimizationSummary;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteStopAccess;
use Bitrix\StaffTrack\Public\Command\Delivery\ExpireRouteOptimization;
use Bitrix\StaffTrack\Public\Command\Delivery\RunRouteOptimization;

/**
 * The outcome of a calculation of the order of a driver the page asks by its id (PRD Д-17, Р41), as it is stored.
 * A calculation still running after its deadline gets its outcome from {@see ExpireRouteOptimization} before the read.
 *
 * @phpstan-import-type Summary from OptimizationSummary
 */
class RouteOptimizationProvider
{
	public function __construct(
		protected readonly int $userId,
		private readonly ExecutorScheduleService $schedules = new ExecutorScheduleService(),
		private readonly RouteStopAccess $places = new RouteStopAccess(),
	)
	{
	}

	/**
	 * @param list<int> $ids
	 * @return list<array{id: int, status: string}>
	 */
	public function statuses(array $ids): array
	{
		$repository = new OptimizationRepository();
		$jobs = $repository->statusesForAuthor($ids, $this->userId);
		$deadline = time() - RunRouteOptimization::DEADLINE_SECONDS;
		$expired = array_filter(
			$jobs,
			static fn (array $job): bool => $job['status'] === OptimizationRepository::STATUS_RUNNING
				&& $job['startedAt'] <= $deadline,
		);
		if ($expired !== [])
		{
			$expire = new ExpireRouteOptimization();
			foreach ($expired as $job)
			{
				$expire->execute($job['id']);
			}

			$jobs = $repository->statusesForAuthor($ids, $this->userId);
		}

		return array_map(
			static fn (array $job): array => ['id' => $job['id'], 'status' => $job['status']],
			$jobs,
		);
	}

	/**
	 * @return array{status: string, order?: list<int>, summary?: Summary|null}|null null when there is no such
	 *     calculation. `status`: queued, running, applied, no_better, failed, changed or undone; an applied one carries the
	 *     visible stops in their applied order and the stored summary ({@see OptimizationSummary::of()}) when the
	 *     viewer can read the places of all stops in both orders
	 */
	public function get(int $id): ?array
	{
		$optimization = (new OptimizationRepository())->get($id);
		if ($optimization === null)
		{
			return null;
		}

		$answer = ['status' => $optimization['status']];
		if ($optimization['status'] === OptimizationRepository::STATUS_APPLIED)
		{
			$order = $optimization['newOrder'] ?? [];
			$previous = array_column($optimization['prevOrder'] ?? [], 'id');
			$ids = array_values(array_unique([...$previous, ...$order]));
			$owners = (new StopRepository())->placeOwnersByIds($ids);
			$visible = array_diff_key($owners, $this->places->hiddenIds($this->userId, $owners));
			$answer['order'] = array_values(array_filter($order, static fn (int $id): bool => isset($visible[$id])));
			// Both phases include the full route. A removed stop's old permissions cannot be established.
			$summary = $order !== [] && count($visible) === count($ids) ? $optimization['summary'] : null;
			if ($summary !== null && !$this->schedules->canViewPlannedHours())
			{
				// Stored summaries do not record which times and delays depend on a personal shift.
				foreach (['before', 'after'] as $phase)
				{
					if (is_array($summary[$phase] ?? null))
					{
						$summary[$phase]['start'] = null;
						$summary[$phase]['end'] = null;
						$summary[$phase]['lateCount'] = 0;
						$summary[$phase]['lateMinutes'] = 0;
					}
				}
				if (is_array($summary['diff'] ?? null))
				{
					$summary['diff']['lateCount'] = 0;
					$summary['diff']['lateMinutes'] = 0;
					$summary['diff']['endMinutes'] = null;
				}
			}
			/** @var Summary|null $summary written by the job */
			$answer['summary'] = $summary;
		}

		return $answer;
	}
}
