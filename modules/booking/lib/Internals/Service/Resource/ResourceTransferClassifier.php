<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Service\Resource;

use Bitrix\Booking\Entity\Booking\Booking;
use Bitrix\Booking\Entity\Booking\BookingCollection;
use Bitrix\Booking\Entity\DatePeriod;
use Bitrix\Booking\Entity\Resource\Resource;
use Bitrix\Booking\Entity\Resource\ResourceCollection;
use Bitrix\Booking\Entity\Slot\Range;
use Bitrix\Booking\Internals\Service\EventIntersection\DatePeriodWithDatePeriod;
use Bitrix\Booking\Internals\Service\EventIntersection\RruleWithDatePeriod;
use Bitrix\Booking\Internals\Service\Rrule;
use Bitrix\Booking\Provider\OccupancyProvider;

/**
 * Stricter than the module overlap policy: occupancy, non-working time and unavailability all conflict.
 */
class ResourceTransferClassifier
{
	public function __construct(
		private readonly OccupancyProvider $occupancyProvider = new OccupancyProvider(),
		private readonly ResourceUnavailabilityService $unavailabilityService = new ResourceUnavailabilityService(),
	)
	{
	}

	/**
	 * Conflict is counted by the target alone: a transfer replaces the closed resource and leaves the rest.
	 *
	 * @return array{transferable: BookingCollection, conflicted: BookingCollection}
	 */
	public function classify(
		Resource $target,
		DatePeriod|null $period,
		BookingCollection $bookings,
		int $now,
	): array
	{
		$taken = $this->collectOccupancy($target, $period, $this->collectIds($bookings));

		$transferable = new BookingCollection();
		$conflicted = new BookingCollection();

		foreach ($this->orderById($bookings) as $booking)
		{
			$datePeriod = $booking->getDatePeriod();

			if ($datePeriod === null || $this->isConflicted($booking, $datePeriod, $target, $taken, $now))
			{
				$conflicted->add($booking);

				continue;
			}

			$transferable->add($booking);

			// the booking that just moved occupies the target for every booking after it
			$this->addToOccupancy($taken, $booking);
		}

		return [
			'transferable' => $transferable,
			'conflicted' => $conflicted,
		];
	}

	/**
	 * @param array<int, array{from: int, to: int, rrule: Rrule|null, period: DatePeriod}> $taken
	 */
	private function isConflicted(
		Booking $booking,
		DatePeriod $datePeriod,
		Resource $target,
		array $taken,
		int $now,
	): bool
	{
		// changing the resource of a series moves every occurrence, past the period and beyond any horizon
		if ($booking->isEventRecurring())
		{
			return true;
		}

		return
			$this->unavailabilityService->hits($datePeriod, $target, $now)
			|| $this->isTaken($datePeriod, $taken)
			|| !$this->isWithinWorkingHours($target, $datePeriod)
		;
	}

	/**
	 * A booking being sorted out already lies in the occupancy of the target and would conflict with itself.
	 *
	 * @param int[] $excludedIds
	 * @return array<int, array{from: int, to: int, rrule: Rrule|null, period: DatePeriod}>
	 */
	private function collectOccupancy(Resource $target, DatePeriod|null $period, array $excludedIds): array
	{
		if ($period === null)
		{
			return [];
		}

		$taken = [];

		$occupancy = $this->occupancyProvider->getOccupancy(new ResourceCollection($target), $period);
		/** @var Booking $event */
		foreach ($occupancy as $event)
		{
			$id = $event->getId();
			if ($id !== null && in_array($id, $excludedIds, true))
			{
				continue;
			}

			$taken[] = $this->makeOccupancyEntry($event);
		}

		usort($taken, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);

		return $taken;
	}

	/**
	 * The whole event is kept, not its period: a series holds slots its first occurrence does not cover.
	 *
	 * @return array{from: int, to: int, rrule: Rrule|null, period: DatePeriod}
	 */
	private function makeOccupancyEntry(Booking $event): array
	{
		$period = $event->getEventDatePeriod();
		$rrule = $event->isEventRecurring() ? $event->getEventRrule() : null;

		if ($rrule === null)
		{
			return [
				'from' => $period->getDateFrom()->getTimestamp(),
				'to' => $period->getDateTo()->getTimestamp(),
				'rrule' => null,
				'period' => $period,
			];
		}

		// a series whose horizon cannot be worked out is bounded by nothing, so nothing is cut off it
		$until = $rrule->getUntil();

		return [
			'from' => $rrule->getRrule()->getStartDate()->getTimestamp(),
			'to' => $until?->getTimestamp() ?? PHP_INT_MAX,
			'rrule' => $rrule,
			'period' => $period,
		];
	}

	/**
	 * Entries are sorted by start, so the walk stops at the first one starting after the booking ends.
	 *
	 * @param array<int, array{from: int, to: int, rrule: Rrule|null, period: DatePeriod}> $taken
	 */
	private function isTaken(DatePeriod $datePeriod, array $taken): bool
	{
		$from = $datePeriod->getDateFrom()->getTimestamp();
		$to = $datePeriod->getDateTo()->getTimestamp();

		foreach ($taken as $entry)
		{
			if ($entry['from'] >= $to)
			{
				break;
			}

			if ($entry['to'] <= $from)
			{
				continue;
			}

			$doIntersect = $entry['rrule'] === null
				? (new DatePeriodWithDatePeriod())->doIntersect($entry['period'], $datePeriod)
				: (new RruleWithDatePeriod())->doIntersect($entry['rrule'], $datePeriod)
			;

			if ($doIntersect)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<int, array{from: int, to: int, rrule: Rrule|null, period: DatePeriod}> $taken
	 */
	private function addToOccupancy(array &$taken, Booking $booking): void
	{
		$entry = $this->makeOccupancyEntry($booking);

		$position = count($taken);
		while ($position > 0 && $taken[$position - 1]['from'] > $entry['from'])
		{
			$position--;
		}

		array_splice($taken, $position, 0, [$entry]);
	}

	/**
	 * @return int[]
	 */
	private function collectIds(BookingCollection $bookings): array
	{
		$ids = [];

		foreach ($bookings as $booking)
		{
			$id = $booking->getId();
			if ($id !== null)
			{
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * A booking may run over midnight, so windows of neighbouring days are laid end to end and a gap fails it.
	 */
	private function isWithinWorkingHours(Resource $resource, DatePeriod $datePeriod): bool
	{
		$until = $datePeriod->getDateTo()->getTimestamp();
		$covered = $datePeriod->getDateFrom()->getTimestamp();

		foreach ($this->collectWorkingWindows($resource, $datePeriod) as $window)
		{
			// windows are sorted by start, so a gap here can no longer be closed
			if ($window['from'] > $covered)
			{
				return false;
			}

			$covered = max($covered, $window['to']);

			if ($covered >= $until)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * A window is built on the date of its own day: the range offset shifts across a daylight change.
	 *
	 * @return array<int, array{from: int, to: int}>
	 */
	private function collectWorkingWindows(Resource $resource, DatePeriod $datePeriod): array
	{
		$windows = [];
		// the walk goes by days from midnight: an evening booking would otherwise skip the morning it ends in
		$day = $datePeriod->getDateFrom()->setTime(0, 0);
		$lastTs = $datePeriod->getDateTo()->getTimestamp();

		while ($day->getTimestamp() < $lastTs)
		{
			/** @var Range $slotRange */
			foreach ($resource->getSlotRanges() as $slotRange)
			{
				if (!in_array($day->format('D'), $slotRange->getWeekDays(), true))
				{
					continue;
				}

				$window = $slotRange->makeDatePeriod($day);

				$windows[] = [
					'from' => $window->getDateFrom()->getTimestamp(),
					'to' => $window->getDateTo()->getTimestamp(),
				];
			}

			$day = $day->add(new \DateInterval('P1D'));
		}

		usort($windows, static fn(array $a, array $b): int => $a['from'] <=> $b['from']);

		return $windows;
	}

	/**
	 * @return Booking[]
	 */
	private function orderById(BookingCollection $bookings): array
	{
		$ordered = $bookings->getCollectionItems();
		usort($ordered, static fn(Booking $a, Booking $b) => (int)$a->getId() <=> (int)$b->getId());

		return $ordered;
	}
}
