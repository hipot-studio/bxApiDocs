<?php

namespace Bitrix\StaffTrack\Public\Services;

use Bitrix\Main\Diag\LoggerFactory;
use Bitrix\StaffTrack\Internal\Entity\CheckInSource;
use Bitrix\StaffTrack\Internal\Entity\CheckInType;
use Bitrix\StaffTrack\Public\Command\Office\AcceptWebPresenceSignal;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class CheckInMarkerAggregator
{
	public const KIND_MANUAL = 'manual';
	public const KIND_STAY = 'stay';
	public const KIND_MERGED = 'merged';

	private const KIND_TECHNICAL = 'technical';

	private const DESCRIPTION_ENTER = 'ENTER';
	private const DESCRIPTION_LEAVE = 'LEAVE';

	private const RUN_FORWARD = 1;
	private const RUN_BACKWARD = -1;

	private const MERGE_RADIUS_METERS = 30;
	private const STOP_RADIUS_METERS = 50;
	private const CROSS_SOURCE_MERGE_RADIUS_METERS = 100;
	// Silence splits a visit, in step with CheckInProvider::GAP_THRESHOLD_SEC: how long the track may
	// confirm nothing before a manual check-in and a stay at the same place count as two visits.
	private const MERGE_UNSEEN_GAP_MAX_SEC = 1800;
	// How long the day may say nothing before the coverage of a stay breaks. The same silence as the one
	// above and for the same reason, kept apart from it on purpose: that one decides whether two rows are
	// one visit, this one decides what a card is allowed to claim about a stay.
	private const COVERAGE_UNSEEN_GAP_MAX_SEC = 1800;
	private const EARTH_RADIUS_METERS = 6_371_000;

	private const LOGGER_ID = 'stafftrack.check_in.marker_aggregator';

	private ?LoggerInterface $logger = null;

	/**
	 * @param array<int, array{id: int, entityType: int, description: string, latitude: ?float, longitude: ?float, address: string, timestamp: int, userTimezone: int, source?: int, divergent?: bool}> $events
	 * @return array<int, array{kind: string, event: array, duration: ?int, observedDuration: ?int, auto: ?array, timestamp: int, endTimestamp: int, sources: list<int>, divergent: bool}>
	 */
	public function buildMarkers(
		array $events,
		?int $dayCloseTimestamp = null,
		?int $workDayClosedAt = null,
	): array
	{
		$items = $this->mergeStaysAcrossSources($this->extendLastWebStayToDayClose(
			$this->collapseAutoCheckIns($events, $dayCloseTimestamp),
			$workDayClosedAt,
		));
		$merged = $this->mergeManualWithStays($items);

		return $this->filterTechnical($merged);
	}

	/**
	 * The spans of the day whose technical points can change what {@see buildMarkers()} answers: the gaps
	 * of every manual check-in and stay isNear() lets be one stop. A superset of the pairs the merge really
	 * evaluates - a span too many costs rows and changes no marker. Only marker events of $events are read.
	 *
	 * @param array<int, array{id: int, entityType: int, description: string, latitude: ?float, longitude: ?float, address: string, timestamp: int, userTimezone: int, source?: int}> $events
	 * @return array<int, array{0: int, 1: int}> disjoint spans (low, high), the bounds themselves excluded
	 */
	public function collectMergeGapIntervals(array $events, ?int $dayCloseTimestamp = null): array
	{
		$items = $this->mergeStaysAcrossSources($this->collapseAutoCheckIns($events, $dayCloseTimestamp));

		$manuals = [];
		$stays = [];
		foreach ($items as $item)
		{
			if ($item['kind'] === self::KIND_MANUAL)
			{
				$manuals[] = $item;
			}
			elseif ($item['kind'] === self::KIND_STAY)
			{
				$stays[] = $item;
			}
		}

		$intervals = [];
		foreach ($manuals as $manual)
		{
			foreach ($stays as $stay)
			{
				if (!$this->isNear($manual['event'], $stay['event']))
				{
					continue;
				}

				[$low, $high] = $this->gapInterval($manual, $stay);
				// A manual check-in taken inside the stay gives reversed bounds and no points at all,
				// the same empty set isSameVisit() walks for such a pair.
				if ($low >= $high)
				{
					continue;
				}

				$intervals[] = [$low, $high];
			}
		}

		return $this->mergeIntervals($intervals);
	}

	/**
	 * @param array<int, array{0: int, 1: int}> $intervals
	 * @return array<int, array{0: int, 1: int}>
	 */
	private function mergeIntervals(array $intervals): array
	{
		usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

		$merged = [];
		foreach ($intervals as [$low, $high])
		{
			$last = array_key_last($merged);
			if ($last !== null && $low <= $merged[$last][1])
			{
				$merged[$last] = [$merged[$last][0], max($merged[$last][1], $high)];
				continue;
			}

			$merged[] = [$low, $high];
		}

		return $merged;
	}

	/**
	 * @param array<int, array> $events
	 * @return array<int, array>
	 */
	private function collapseAutoCheckIns(array $events, ?int $dayCloseTimestamp): array
	{
		$events = $this->ensureOrderedByTime($events);

		$items = [];
		$openEnters = [];
		$coveredUntil = [];

		foreach ($events as $event)
		{
			$source = self::sourceOf($event);

			// A manual check-in never closes an open stay: the real LEAVE stays the visit boundary,
			// the same open-enter model as DailyStatsUpdater::calculateDelta().
			if ($event['entityType'] === CheckInType::MANUAL->value)
			{
				$items[] = $this->makeManual($event);
				$coveredUntil[$source] = $this->extendCoverage($coveredUntil[$source] ?? null, $event['timestamp']);
				continue;
			}

			if ($event['description'] === self::DESCRIPTION_ENTER)
			{
				if (isset($openEnters[$source]))
				{
					// The arrival that closes the stay is a record like any other: it carries the coverage
					// if it follows one closely enough, and it ends the silence otherwise.
					$items[] = $this->makeStay(
						$openEnters[$source],
						$event['timestamp'],
						$this->extendCoverage($coveredUntil[$source] ?? null, $event['timestamp']),
					);
				}

				$openEnters[$source] = $event;
				$coveredUntil[$source] = $event['timestamp'];
				continue;
			}

			if ($event['description'] === self::DESCRIPTION_LEAVE && isset($openEnters[$source]))
			{
				// The tracker dates a LEAVE by stayObservedUntil - the moment it last saw the stay -
				// so a departure of its own answers for the whole stay however silent it was.
				$items[] = $this->withPointOf(
					$this->makeStay($openEnters[$source], $event['timestamp'], $event['timestamp']),
					$event,
				);
				unset($openEnters[$source], $coveredUntil[$source]);
				continue;
			}

			// Everything else, a departure with no stay behind it included, is a record of the day and
			// nothing more: it carries the coverage of whatever stay is open, and opens none of its own.
			$items[] = $this->makeTechnical($event);
			$coveredUntil[$source] = $this->extendCoverage($coveredUntil[$source] ?? null, $event['timestamp']);
		}

		uasort($openEnters, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

		foreach ($openEnters as $source => $openEnter)
		{
			$closeTimestamp = $this->resolveOpenEnterClose($openEnter, $dayCloseTimestamp);
			$items[] = $this->makeStay(
				$openEnter,
				$closeTimestamp,
				$this->extendCoverage($coveredUntil[$source] ?? null, $closeTimestamp),
			);
		}

		return $items;
	}

	/**
	 * @param array<int, array> $items
	 * @return array<int, array>
	 */
	private function extendLastWebStayToDayClose(array $items, ?int $workDayClosedAt): array
	{
		if ($workDayClosedAt === null || $items === [])
		{
			return $items;
		}

		$lastKey = null;
		$isLastAlone = false;
		foreach ($items as $key => $item)
		{
			if ($lastKey === null || $item['endTimestamp'] > $items[$lastKey]['endTimestamp'])
			{
				$lastKey = $key;
				$isLastAlone = true;
			}
			elseif ($item['endTimestamp'] === $items[$lastKey]['endTimestamp'])
			{
				$isLastAlone = false;
			}
		}

		$last = $items[$lastKey];
		if (
			!$isLastAlone
			|| $last['kind'] !== self::KIND_STAY
			|| $last['sources'] !== [CheckInSource::WEB->value]
			|| $workDayClosedAt <= $last['endTimestamp']
			|| $workDayClosedAt - $last['endTimestamp'] > AcceptWebPresenceSignal::STAY_GAP_MAX_SEC
		)
		{
			return $items;
		}

		$items[$lastKey]['endTimestamp'] = $workDayClosedAt;
		$items[$lastKey]['duration'] = $workDayClosedAt - $last['timestamp'];

		return $items;
	}

	/**
	 * How far the records of the day carry the coverage of the stay that is open. A stay writes nothing
	 * while it holds, so coverage is not a count of points but a chain of them: it reaches the next record
	 * while the step to it is a step the track may take in silence, and stops at the first one that is not.
	 */
	private function extendCoverage(?int $coveredUntil, int $timestamp): ?int
	{
		if ($coveredUntil === null || $timestamp - $coveredUntil > self::COVERAGE_UNSEEN_GAP_MAX_SEC)
		{
			return $coveredUntil;
		}

		return $timestamp;
	}

	/**
	 * Both entry points of the class collapse the day here, so the order the merge relies on is settled
	 * once. A day that breaks it is sorted and reported rather than refused, see reportUnorderedEvents().
	 *
	 * @param array<int, array> $events
	 * @return array<int, array>
	 */
	private function ensureOrderedByTime(array $events): array
	{
		if ($this->isOrderedByTime($events))
		{
			return $events;
		}

		$this->reportUnorderedEvents(count($events));

		// The same order the callers normalize a day into: time first, the id of the row to settle a tie.
		usort(
			$events,
			static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp'] ?: $a['id'] <=> $b['id'],
		);

		return $events;
	}

	/**
	 * @param array<int, array> $events
	 */
	private function isOrderedByTime(array $events): bool
	{
		$previous = null;
		foreach ($events as $event)
		{
			if ($previous !== null && $event['timestamp'] < $previous)
			{
				return false;
			}

			$previous = $event['timestamp'];
		}

		return true;
	}

	/**
	 * An unordered day is a defect of the caller, and the journal is the whole of the report: the call
	 * is not stopped anywhere, assertions or not. buildMarkers() answers the reading of an employee day,
	 * so a stop would turn a repairable input into a day that cannot be read at all.
	 */
	private function reportUnorderedEvents(int $eventCount): void
	{
		$this->getLogger()->warning('Check-in events came unordered by time, the marker build sorted them', [
			'eventCount' => $eventCount,
		]);
	}

	protected function getLogger(): LoggerInterface
	{
		$this->logger ??= (new LoggerFactory())->createById(self::LOGGER_ID) ?? new NullLogger();

		return $this->logger;
	}

	private function resolveOpenEnterClose(array $openEnter, ?int $dayCloseTimestamp): int
	{
		if ($dayCloseTimestamp !== null && $dayCloseTimestamp >= $openEnter['timestamp'])
		{
			return $dayCloseTimestamp;
		}

		return time();
	}

	/**
	 * The duration of a stay is the span between its own ends and needs no other moment. The observed part
	 * is how far past the arrival the records of the day still reach: the two part company exactly where
	 * the day stopped confirming anything.
	 *
	 * @param ?int $observedUntil how far the coverage of this stay reached, null when it reached nowhere
	 */
	private function makeStay(array $enter, int $closeTimestamp, ?int $observedUntil): array
	{
		$enterTimestamp = $enter['timestamp'];
		// The observed part is a part of the stay: it starts at the arrival and ends no later than the
		// stay does, whatever the caller hands over and whichever way round the ends of the day are.
		$observedBound = min($closeTimestamp, $observedUntil ?? $enterTimestamp);

		return [
			'kind' => self::KIND_STAY,
			'event' => $enter,
			'duration' => $closeTimestamp - $enterTimestamp,
			'observedDuration' => max(0, $observedBound - $enterTimestamp),
			'auto' => null,
			'timestamp' => $enterTimestamp,
			'endTimestamp' => $closeTimestamp,
			'sources' => [self::sourceOf($enter)],
			'divergent' => self::isDivergent($enter),
		];
	}

	private function makeManual(array $event): array
	{
		return [
			'kind' => self::KIND_MANUAL,
			'event' => $event,
			'duration' => null,
			'observedDuration' => null,
			'auto' => null,
			'timestamp' => $event['timestamp'],
			'endTimestamp' => $event['timestamp'],
			'sources' => [self::sourceOf($event)],
			'divergent' => self::isDivergent($event),
		];
	}

	private function makeTechnical(array $event): array
	{
		return [
			'kind' => self::KIND_TECHNICAL,
			'event' => $event,
			'duration' => null,
			'observedDuration' => null,
			'auto' => null,
			'timestamp' => $event['timestamp'],
			'endTimestamp' => $event['timestamp'],
			'sources' => [self::sourceOf($event)],
			'divergent' => self::isDivergent($event),
		];
	}

	/**
	 * @param array<int, array> $items
	 * @return array<int, array>
	 */
	private function mergeStaysAcrossSources(array $items): array
	{
		$manualTimestamps = [];
		foreach ($items as $item)
		{
			if ($item['kind'] === self::KIND_MANUAL)
			{
				$manualTimestamps[] = $item['timestamp'];
			}
		}

		$result = [];
		$groups = [];

		foreach ($items as $item)
		{
			if ($item['kind'] !== self::KIND_STAY)
			{
				$result[] = $item;
				continue;
			}

			$matchedKeys = [];
			foreach ($groups as $key => $members)
			{
				if ($this->continuesAnyMemberAcrossSources($members, $item, $manualTimestamps))
				{
					$matchedKeys[] = $key;
				}
			}

			if ($matchedKeys === [])
			{
				$result[] = $item;
				$groups[array_key_last($result)] = [$item];
				continue;
			}

			sort($matchedKeys);
			$groupKey = $matchedKeys[0];
			$members = [];
			foreach ($matchedKeys as $key)
			{
				$members = [...$members, ...$groups[$key]];
				unset($groups[$key], $result[$key]);
			}
			$members[] = $item;

			$groups[$groupKey] = $members;
			$result[$groupKey] = $this->joinAllStays($members);
		}

		ksort($result);

		return array_values($result);
	}

	/**
	 * @param list<array> $members
	 * @param int[] $manualTimestamps
	 */
	private function continuesAnyMemberAcrossSources(array $members, array $stay, array $manualTimestamps): bool
	{
		$source = self::sourceOf($stay['event']);
		foreach ($members as $member)
		{
			if (
				self::sourceOf($member['event']) !== $source
				&& $this->continuesStayAcrossSources($member, $stay, $manualTimestamps)
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param non-empty-list<array> $members
	 */
	private function joinAllStays(array $members): array
	{
		usort($members, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

		$joined = $members[0];
		foreach (array_slice($members, 1) as $member)
		{
			$joined = $this->joinStays($joined, $member);
		}

		return $joined;
	}

	/**
	 * @param int[] $manualTimestamps
	 */
	private function continuesStayAcrossSources(array $previous, array $next, array $manualTimestamps): bool
	{
		$gapStart = min($previous['endTimestamp'], $next['endTimestamp']);
		$gapEnd = max($previous['timestamp'], $next['timestamp']);

		if (
			$previous['divergent']
			|| $next['divergent']
			|| $gapEnd - $gapStart > self::MERGE_UNSEEN_GAP_MAX_SEC
		)
		{
			return false;
		}

		foreach ($manualTimestamps as $timestamp)
		{
			if ($timestamp > $gapStart && $timestamp < $gapEnd)
			{
				return false;
			}
		}

		$first = $previous['event'];
		$second = $next['event'];

		if (
			$first['latitude'] !== null && $first['longitude'] !== null
			&& $second['latitude'] !== null && $second['longitude'] !== null
		)
		{
			$distance = $this->flatDistanceInMeters(
				$first['latitude'],
				$first['longitude'],
				$second['latitude'],
				$second['longitude'],
			);

			if ($distance <= self::CROSS_SOURCE_MERGE_RADIUS_METERS)
			{
				return true;
			}
		}

		return $first['address'] !== '' && $first['address'] === $second['address'];
	}

	private function joinStays(array $previous, array $next): array
	{
		if ($next['timestamp'] < $previous['timestamp'])
		{
			[$previous, $next] = [$next, $previous];
		}

		$start = $previous['timestamp'];
		$end = max($previous['endTimestamp'], $next['endTimestamp']);
		$previousObservedUntil = $start + (int)$previous['observedDuration'];
		$observedUntil = $previousObservedUntil >= $previous['endTimestamp']
			? max($previousObservedUntil, $next['timestamp'] + (int)$next['observedDuration'])
			: $previousObservedUntil
		;

		return $this->withPointsOf($this->makeStay($previous['event'], $end, $observedUntil), $previous, $next);
	}

	private function withPointOf(array $item, array $event): array
	{
		$item['sources'] = self::orderSources([...$item['sources'], self::sourceOf($event)]);
		$item['divergent'] = $item['divergent'] || self::isDivergent($event);

		return $item;
	}

	private function withPointsOf(array $item, array ...$parts): array
	{
		$sources = $item['sources'];
		foreach ($parts as $part)
		{
			$sources = [...$sources, ...$part['sources']];
			$item['divergent'] = $item['divergent'] || $part['divergent'];
		}
		$item['sources'] = self::orderSources($sources);

		return $item;
	}

	/**
	 * @param array<int> $sources
	 * @return list<int>
	 */
	private static function orderSources(array $sources): array
	{
		$sources = array_values(array_unique($sources));
		usort(
			$sources,
			static fn (int $a, int $b): int
				=> ($b === CheckInSource::MOBILE->value) <=> ($a === CheckInSource::MOBILE->value) ?: $a <=> $b,
		);

		return $sources;
	}

	private static function sourceOf(array $event): int
	{
		return (int)($event['source'] ?? CheckInSource::MOBILE->value);
	}

	private static function isDivergent(array $event): bool
	{
		return (bool)($event['divergent'] ?? false);
	}

	/**
	 * @param array<int, array> $items
	 * @return array<int, array>
	 */
	private function mergeManualWithStays(array $items): array
	{
		$mergedManual = $this->pairManualsWithStays($items);
		$consumedStay = array_flip($mergedManual);

		$result = [];
		foreach ($items as $key => $item)
		{
			if ($item['kind'] === self::KIND_STAY && isset($consumedStay[$key]))
			{
				continue;
			}

			if ($item['kind'] === self::KIND_MANUAL && isset($mergedManual[$key]))
			{
				$result[] = $this->makeMerged($item, $items[$mergedManual[$key]]);
				continue;
			}

			$result[] = $item;
		}

		return $result;
	}

	/**
	 * Which stay each manual check-in takes. The pairs go the closest in time first: a stay goes to the manual
	 * check-in nearest to it, so a series of check-ins before the arrival hands it to the last one. A tie goes
	 * to the earlier manual check-in, then to the earlier stay. A pair is taken while both of its ends are free
	 * and isSameVisit() finds one visit; a pair it rejects does not block the remaining ones.
	 *
	 * The pairs are never listed: over a period of visits to one office every manual check-in is near every
	 * stay. Each manual check-in walks the stays in two runs that already follow its gap, see nextPairOfRun(),
	 * and a heap holds the head of every run - two pairs per manual check-in at most, ordered as the gap
	 * orders them. A run steps over the stays already taken and ends once its manual check-in is taken.
	 *
	 * @param array<int, array> $items
	 * @return array<int, int> the stay key by the key of the manual check-in that takes it
	 */
	private function pairManualsWithStays(array $items): array
	{
		$technical = array_values(
			array_filter($items, static fn (array $it): bool => $it['kind'] === self::KIND_TECHNICAL),
		);

		$manualKeys = [];
		$stayKeys = [];
		foreach ($items as $key => $item)
		{
			if ($item['kind'] === self::KIND_MANUAL)
			{
				$manualKeys[] = $key;
			}
			elseif ($item['kind'] === self::KIND_STAY)
			{
				$stayKeys[] = $key;
			}
		}

		[$staysByStart, $reachByStart, $staysByEnd, $endsByEnd] = $this->orderStayRuns($items, $stayKeys);
		$runs = [self::RUN_FORWARD => $staysByStart, self::RUN_BACKWARD => $staysByEnd];

		$heads = $this->createPairHeap();
		$consumedStay = [];
		$mergedManual = [];
		foreach ($manualKeys as $manualKey)
		{
			$timestamp = $items[$manualKey]['timestamp'];
			$firstPositions = [
				self::RUN_FORWARD => $this->firstIndexAtLeast($reachByStart, $timestamp),
				self::RUN_BACKWARD => $this->firstIndexAtLeast($endsByEnd, $timestamp) - 1,
			];
			foreach ($firstPositions as $direction => $position)
			{
				$head = $this->nextPairOfRun($items, $runs, $direction, $position, $manualKey, $consumedStay);
				if ($head !== null)
				{
					$heads->insert($head);
				}
			}
		}

		while (!$heads->isEmpty())
		{
			[, , , $manualKey, $stayKey, $direction, $position] = $heads->extract();
			if (isset($mergedManual[$manualKey]))
			{
				continue;
			}

			if (!isset($consumedStay[$stayKey]) && $this->isSameVisit($items[$manualKey], $items[$stayKey], $technical))
			{
				$consumedStay[$stayKey] = true;
				$mergedManual[$manualKey] = $stayKey;
				continue;
			}

			$position += $direction;
			$head = $this->nextPairOfRun($items, $runs, $direction, $position, $manualKey, $consumedStay);
			if ($head !== null)
			{
				$heads->insert($head);
			}
		}

		return $mergedManual;
	}

	/**
	 * The heads of the runs compare as tuples: the gap, the time of the manual check-in, the time of the stay,
	 * then their keys, which no two pairs share. That is the order of the merge, the rest only finds the run.
	 *
	 * @return \SplMinHeap<array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int}>
	 */
	protected function createPairHeap(): \SplMinHeap
	{
		return new \SplMinHeap();
	}

	/**
	 * The stays in the two orders the runs walk. Forward: by start, with the farthest moment reached so far,
	 * whatever the ends of the stays before. Backward: by end, the later start first within an equal end, so
	 * that a walk from the end down meets the earlier start first.
	 *
	 * @param array<int, array> $items
	 * @param list<int> $stayKeys
	 * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>} stays by start, their reach,
	 *   stays by end and their ends
	 */
	private function orderStayRuns(array $items, array $stayKeys): array
	{
		$starts = [];
		$ends = [];
		foreach ($stayKeys as $stayKey)
		{
			$starts[] = $items[$stayKey]['timestamp'];
			$ends[] = $items[$stayKey]['endTimestamp'];
		}

		$staysByStart = $stayKeys;
		$startsByStart = $starts;
		array_multisort($startsByStart, $staysByStart);

		$reachByStart = [];
		$reach = PHP_INT_MIN;
		foreach ($staysByStart as $stayKey)
		{
			$reach = max($reach, $items[$stayKey]['timestamp'], $items[$stayKey]['endTimestamp']);
			$reachByStart[] = $reach;
		}

		$staysByEnd = $stayKeys;
		$endsByEnd = $ends;
		$startsByEnd = $starts;
		array_multisort($endsByEnd, SORT_ASC, $startsByEnd, SORT_DESC, $staysByEnd, SORT_DESC);

		return [$staysByStart, $reachByStart, $staysByEnd, $endsByEnd];
	}

	/**
	 * The next pair of the manual check-in in its run, from the position on. The forward run walks the stays
	 * by start and takes the ones the manual check-in is not after: the gap is zero inside a stay and grows
	 * with the start past it. The backward run walks the stays by end down and takes the ones that are over
	 * before the manual check-in: the gap grows as the end goes back. Both meet the earlier start first
	 * within an equal gap. isNear() is asked once per pair the run meets, after the cheaper checks.
	 *
	 * @param array<int, array> $items
	 * @param array<int, list<int>> $runs stay keys in the order of each run, by its direction
	 * @param array<int, true> $consumedStay
	 * @return ?array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int} the gap, the time of the manual
	 *   check-in, the time of the stay, their keys, then the direction and the position of the run
	 */
	private function nextPairOfRun(
		array $items,
		array $runs,
		int $direction,
		int $position,
		int $manualKey,
		array $consumedStay,
	): ?array
	{
		$manual = $items[$manualKey];
		$run = $runs[$direction];
		$isBackward = $direction === self::RUN_BACKWARD;
		for (; isset($run[$position]); $position += $direction)
		{
			$stayKey = $run[$position];
			$stay = $items[$stayKey];
			if (
				isset($consumedStay[$stayKey])
				|| $this->isStayOverBefore($stay, $manual) !== $isBackward
				|| !$this->isNear($manual['event'], $stay['event'])
			)
			{
				continue;
			}

			return [
				$this->timeGap($manual, $stay),
				$manual['timestamp'],
				$stay['timestamp'],
				$manualKey,
				$stayKey,
				$direction,
				$position,
			];
		}

		return null;
	}

	/**
	 * Whether the stay started and ended before the manual check-in: the one case of gapInterval() where
	 * the gap is measured from the end of the stay and is not empty.
	 */
	private function isStayOverBefore(array $stay, array $manual): bool
	{
		return $stay['timestamp'] < $manual['timestamp'] && $stay['endTimestamp'] < $manual['timestamp'];
	}

	/**
	 * @param list<int> $values ordered from the least
	 */
	private function firstIndexAtLeast(array $values, int $bound): int
	{
		$low = 0;
		$high = count($values);

		while ($low < $high)
		{
			$middle = intdiv($low + $high, 2);
			if ($values[$middle] < $bound)
			{
				$low = $middle + 1;
			}
			else
			{
				$high = $middle;
			}
		}

		return $low;
	}

	private function timeGap(array $manual, array $stay): int
	{
		[$low, $high] = $this->gapInterval($manual, $stay);

		return max(0, $high - $low);
	}

	/**
	 * The span the manual check-in and the stay do not share. A manual check-in taken inside the stay
	 * gives an empty span, so the bounds come back in reverse order.
	 *
	 * @return array{0: int, 1: int}
	 */
	private function gapInterval(array $manual, array $stay): array
	{
		if ($manual['timestamp'] <= $stay['timestamp'])
		{
			return [$manual['timestamp'], $stay['timestamp']];
		}

		return [$stay['endTimestamp'], $manual['timestamp']];
	}

	/**
	 * Whether the manual check-in and the stay are one visit. Two rules walk the technical points of the
	 * gap together: the place - every point stands inside STOP_RADIUS_METERS, or the track left and came
	 * back; the presence - no silence longer than MERGE_UNSEEN_GAP_MAX_SEC hides a visit of its own.
	 *
	 * @param array<int, array> $technical points of the day ordered by time, see ensureOrderedByTime()
	 */
	private function isSameVisit(array $manual, array $stay, array $technical): bool
	{
		[$low, $high] = $this->gapInterval($manual, $stay);
		$center = $this->stopCenter($manual['event'], $stay['event']);
		$isSilenceLimited = $high - $low > self::MERGE_UNSEEN_GAP_MAX_SEC;
		if ($center === null && !$isSilenceLimited)
		{
			return true;
		}

		$lastConfirmed = $low;
		$pointCount = count($technical);
		for ($index = $this->firstPointAfter($technical, $low); $index < $pointCount; $index++)
		{
			$point = $technical[$index]['event'];
			if ($point['timestamp'] >= $high)
			{
				break;
			}

			if ($point['latitude'] === null || $point['longitude'] === null)
			{
				continue;
			}

			if ($center !== null && !$this->isInsideStop($center, $point))
			{
				return false;
			}

			if ($isSilenceLimited && $point['timestamp'] - $lastConfirmed > self::MERGE_UNSEEN_GAP_MAX_SEC)
			{
				return false;
			}

			$lastConfirmed = $point['timestamp'];
		}

		return !$isSilenceLimited || $high - $lastConfirmed <= self::MERGE_UNSEEN_GAP_MAX_SEC;
	}

	/**
	 * The first technical point later than the timestamp, found by halving the ordered points instead of
	 * walking the whole day for every pair the merge weighs.
	 *
	 * @param array<int, array> $technical points of the day ordered by time
	 */
	private function firstPointAfter(array $technical, int $timestamp): int
	{
		$low = 0;
		$high = count($technical);

		while ($low < $high)
		{
			$middle = intdiv($low + $high, 2);
			if ($technical[$middle]['event']['timestamp'] <= $timestamp)
			{
				$low = $middle + 1;
			}
			else
			{
				$high = $middle;
			}
		}

		return $low;
	}

	/**
	 * @param array{0: float, 1: float} $center
	 */
	private function isInsideStop(array $center, array $point): bool
	{
		$distance = $this->flatDistanceInMeters($center[0], $center[1], $point['latitude'], $point['longitude']);

		return $distance <= self::STOP_RADIUS_METERS;
	}

	private function isNear(array $manual, array $stay): bool
	{
		$hasCoords =
			$manual['latitude'] !== null && $manual['longitude'] !== null
			&& $stay['latitude'] !== null && $stay['longitude'] !== null;

		if ($hasCoords)
		{
			$distance = $this->flatDistanceInMeters($manual['latitude'], $manual['longitude'], $stay['latitude'], $stay['longitude']);
			if ($distance <= self::MERGE_RADIUS_METERS)
			{
				return true;
			}
		}

		return $manual['address'] !== '' && $manual['address'] === $stay['address'];
	}

	/**
	 * @return ?array{0: float, 1: float}
	 */
	private function stopCenter(array $manual, array $stay): ?array
	{
		if ($stay['latitude'] !== null && $stay['longitude'] !== null)
		{
			return [$stay['latitude'], $stay['longitude']];
		}

		if ($manual['latitude'] !== null && $manual['longitude'] !== null)
		{
			return [$manual['latitude'], $manual['longitude']];
		}

		return null;
	}

	private function makeMerged(array $manual, array $stay): array
	{
		$auto = $stay['event'];

		return [
			'kind' => self::KIND_MERGED,
			'event' => $manual['event'],
			'duration' => $stay['duration'],
			// The manual check-in takes the span of the stay whole, so it takes the evidence for that span
			// on the same terms: both are measured from the arrival the stay opened with.
			'observedDuration' => $stay['observedDuration'],
			'auto' => [
				'id' => $auto['id'],
				'timestamp' => $auto['timestamp'],
				'latitude' => $auto['latitude'],
				'longitude' => $auto['longitude'],
				'address' => $auto['address'],
			],
			'timestamp' => min($manual['timestamp'], $stay['timestamp']),
			'endTimestamp' => max($manual['timestamp'], $stay['endTimestamp']),
			'sources' => self::orderSources([...$manual['sources'], ...$stay['sources']]),
			'divergent' => $manual['divergent'] || $stay['divergent'],
		];
	}

	/**
	 * @param array<int, array> $items
	 * @return array<int, array{kind: string, event: array, duration: ?int, observedDuration: ?int, auto: ?array, timestamp: int, endTimestamp: int, sources: list<int>, divergent: bool}>
	 */
	private function filterTechnical(array $items): array
	{
		$markers = array_values(array_filter($items, static fn (array $it): bool => $it['kind'] !== self::KIND_TECHNICAL));

		usort(
			$markers,
			static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp'] ?: $a['event']['id'] <=> $b['event']['id'],
		);

		return array_map(
			static fn (array $it): array => [
				'kind' => $it['kind'],
				'event' => $it['event'],
				'duration' => $it['duration'],
				'observedDuration' => $it['observedDuration'],
				'auto' => $it['auto'],
				'timestamp' => $it['timestamp'],
				'endTimestamp' => $it['endTimestamp'],
				'sources' => $it['sources'],
				'divergent' => $it['divergent'],
			],
			$markers,
		);
	}

	protected function flatDistanceInMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
	{
		$avgLat = deg2rad(($lat1 + $lat2) / 2);
		$dx = deg2rad($lon2 - $lon1) * cos($avgLat);
		$dy = deg2rad($lat2 - $lat1);

		return self::EARTH_RADIUS_METERS * sqrt($dx * $dx + $dy * $dy);
	}
}
