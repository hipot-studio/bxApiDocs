<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCounts;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCountsCache;

/**
 * The steps of the process of the deliveries section over every date for the user: the points without a driver,
 * waiting for the issue and waiting for their marks ({@see DeliveryCounts}), from the totals kept for the portal
 * ({@see DeliveryCountsCache}). "Today" is the day of the time zone of the user, as the other rules of the section
 * take it.
 *
 * @phpstan-import-type StepCounts from DeliveryCounts
 */
class DeliveryCountersProvider
{
	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @return StepCounts
	 */
	public function get(): array
	{
		return $this->countsCache()->totals($this->today());
	}

	/**
	 * @return array{
	 *     counters: StepCounts,
	 *     windows: array{
	 *         unassigned: array{from: string, to: string},
	 *         awaitingIssue: array{from: string, to: string},
	 *         awaitingMarks: array{from: string, to: string},
	 *     },
	 * }
	 */
	public function getWithWindows(): array
	{
		$today = $this->today();

		return [
			'counters' => $this->countsCache()->totals($today),
			'windows' => [
				'unassigned' => $this->formatWindow(DeliveryCounterRepository::STEP_UNASSIGNED, $today),
				'awaitingIssue' => $this->formatWindow(DeliveryCounterRepository::STEP_AWAITING_ISSUE, $today),
				'awaitingMarks' => $this->formatWindow(DeliveryCounterRepository::STEP_AWAITING_MARKS, $today),
			],
		];
	}

	/** @return array{from: string, to: string} */
	private function formatWindow(string $step, Date $today): array
	{
		$window = DeliveryCounterRepository::stepWindow($step, $today);

		return ['from' => $window['from']->format('Y-m-d'), 'to' => $window['to']->format('Y-m-d')];
	}

	protected function countsCache(): DeliveryCountsCache
	{
		return new DeliveryCountsCache();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}
}
