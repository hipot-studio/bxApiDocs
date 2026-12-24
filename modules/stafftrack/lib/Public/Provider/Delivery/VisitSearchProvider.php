<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DeliveryCounterRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitFilterRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ChangedSheets;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryCounts;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterCriteria;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\FilterSpec;
use Bitrix\StaffTrack\Internal\Service\Delivery\Filter\VisitMatcher;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteStopAccess;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RoutingProblemIndex;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * The search of the deliveries section over every date for the calendar: the points the counters of the steps take
 * ({@see DeliveryCounterRepository::eachPickedPortion()}), the marked and the cancelled ones too, picked as the day
 * picks them on the client and counted by date.
 *
 * - The search, from {@see self::QUERY_MIN_LENGTH} characters on, ignores the case and finds a point by its address
 *   and the name of its driver, and by the name of its client and the number of its deal, a leading `#` aside, only
 *   when the user can read the deal. A shorter search searches nothing.
 * - The drivers picked keep their points; the step `unassigned` asks for the points without a driver and keeps them
 *   whatever drivers are picked.
 * - A step keeps the points its counter counts ({@see DeliveryCounts}): in its window of seven days up to "today" in
 *   the time zone of the user, as {@see DeliveryCountersProvider} takes it, and never a cancelled visit. The search
 *   without a step takes the dates from {@see DeliveryCounterRepository::SEARCH_WINDOW_MONTHS} months before that
 *   today on, the dates ahead too.
 * - The zones picked keep the points that lie in any of them; a point without coordinates lies in none.
 *
 * The database picks the drivers and the step, and the points are read by portions of {@see self::POINT_PORTION}.
 * Each portion is searched on its own and leaves only the numbers of its dates. The search looks at the address,
 * the driver and the number of the deal of a point itself, and CRM finds by the name the clients of the points left
 * in the portion ({@see ClientReader::idsByName()}). The rights to the deals are read only for the points their number
 * or their client found, in batches of {@see self::READ_BATCH}. A client or a deal met in several portions is looked
 * at in each of them.
 *
 * @phpstan-import-type SearchPoint from DeliveryCounterRepository
 * @phpstan-import-type StoredZone from ZoneRepository
 * @phpstan-type MatchedVisit array{stopId: int|null, visitId: int|null}
 * @phpstan-import-type FilterPoint from VisitFilterRepository
 * @phpstan-type PointMark array{date: string, dealId: int}
 */
class VisitSearchProvider
{
	public const STEP_UNASSIGNED = DeliveryCounterRepository::STEP_UNASSIGNED;
	public const STEP_AWAITING_ISSUE = DeliveryCounterRepository::STEP_AWAITING_ISSUE;
	public const STEP_AWAITING_MARKS = DeliveryCounterRepository::STEP_AWAITING_MARKS;
	public const STEPS = [self::STEP_UNASSIGNED, self::STEP_AWAITING_ISSUE, self::STEP_AWAITING_MARKS];
	public const QUERY_MIN_LENGTH = 2;
	public const READ_BATCH = 1000;
	public const POINT_PORTION = 5000;

	private const DEAL_NUMBER_SIGN = '#';

	public function __construct(protected readonly int $userId)
	{
	}

	/**
	 * @param string $query the search as the user typed it
	 * @param int[] $driverIds the drivers picked, none for every driver
	 * @param string|null $step one of {@see self::STEPS}, null for every point; any other step finds nothing
	 * @param int[] $zoneIds the zones picked, none for every place
	 * @return array{count: int, dates: list<array{date: string, count: int}>} the dates ascending, each with the
	 *     points found on it; a date without such points is absent
	 */
	public function find(string $query, array $driverIds, ?string $step, array $zoneIds): array
	{
		if ($step !== null && !in_array($step, self::STEPS, true))
		{
			return ['count' => 0, 'dates' => []];
		}

		$today = $this->today();
		$changedDriverIdsByRun = $step === self::STEP_AWAITING_ISSUE
			? $this->deliveryCounts()->stepChangedSheets($today)
			: [];
		$zones = $this->pickedZones($this->readIds($zoneIds));
		$text = $this->normalize($query);
		$portions = $this->counterRepository()->eachPickedPortion(
			$step === self::STEP_UNASSIGNED ? [] : $this->readIds($driverIds),
			$step,
			$today,
			$changedDriverIdsByRun,
			$this->pointPortion(),
		);

		$counts = [];
		foreach ($portions as $points)
		{
			if ($zones !== null)
			{
				$points = $this->pickByZones($points, $zones);
			}

			$counts = $this->countDates(
				$counts,
				$text === '' ? array_column($points, 'date') : $this->findDates($points, $text),
			);
		}
		ksort($counts, SORT_STRING);

		$dates = [];
		foreach ($counts as $date => $count)
		{
			$dates[] = ['date' => (string)$date, 'count' => $count];
		}

		return ['count' => array_sum($counts), 'dates' => $dates];
	}

	/**
	 * @return array{count: int, dates: list<array{date: string, count: int}>}
	 */
	public function findWithCriteria(FilterCriteria $criteria): array
	{
		$today = $this->today();
		$from = $criteria->from ?? ($criteria->to === null ? DeliveryCounterRepository::searchFrom($today) : null);
		$counts = [];
		foreach ($this->matchedPortions($criteria, $today, $from, $criteria->to, null) as $points)
		{
			$counts = $this->countDates($counts, array_column($points, 'date'));
		}
		ksort($counts, SORT_STRING);

		$dates = [];
		foreach ($counts as $date => $count)
		{
			$dates[] = ['date' => (string)$date, 'count' => $count];
		}

		return ['count' => array_sum($counts), 'dates' => $dates];
	}

	/**
	 * @param list<int> $passedStopIds
	 * @return list<MatchedVisit>
	 */
	public function matchDay(Date $date, FilterCriteria $criteria, array $passedStopIds): array
	{
		if (!$criteria->includesDate($date))
		{
			return [];
		}

		$matched = [];
		foreach ($this->matchedPortions($criteria, $this->today(), $date, $date, $passedStopIds) as $points)
		{
			foreach ($points as $point)
			{
				$matched[] = ['stopId' => $point['stopId'], 'visitId' => $point['visitId']];
			}
		}

		return $matched;
	}

	/**
	 * @param list<int>|null $passedStopIds null when the calendar needs to calculate its check-ins
	 * @return \Generator<int, list<FilterPoint>>
	 */
	private function matchedPortions(
		FilterCriteria $criteria,
		Date $today,
		?Date $from,
		?Date $to,
		?array $passedStopIds,
	): \Generator
	{
		$changedSheets = [];
		if (
			$criteria->includesDate($today)
			&& in_array(FilterSpec::STEP_AWAITING_ISSUE, $criteria->values(FilterSpec::FIELD_STEP), true)
			&& ($to === null || $to->format('Y-m-d') >= $today->format('Y-m-d'))
			&& ($from === null || $from->format('Y-m-d') <= $today->format('Y-m-d'))
		)
		{
			$changedSheets = $this->deliveryCounts()->stepChangedSheets($today);
		}

		$issuedDates = in_array(FilterSpec::STEP_UNISSUED_AFTER_ISSUE, $criteria->values(FilterSpec::FIELD_STEP), true)
			? array_fill_keys($this->counterRepository()->issuedRunDatesFrom($from, $to), true)
			: [];
		$routing = $this->routingProblemIndex($criteria);
		$matcher = new VisitMatcher(
			$this->userId,
			$today,
			$criteria,
			$changedSheets,
			$this->dealReader(),
			$this->clientReader(),
			$this->visitActivityReader(),
			$this->userCards(),
			$this->zoneRepository(),
			$issuedDates,
			routing: $routing,
		);
		$checksChangedOrder = in_array(
			FilterSpec::PROBLEM_ORDER_CHANGED,
			$criteria->values(FilterSpec::FIELD_PROBLEM),
			true,
		);
		$sheets = new ChangedSheets();
		foreach ((new VisitFilterRepository())->eachPortion($from, $to, $this->pointPortion(), $routing !== null) as $points)
		{
			$changedOrder = [];
			if ($checksChangedOrder)
			{
				$runIds = [];
				foreach ($points as $point)
				{
					if ($point['isIssued'] && $point['runId'] !== null)
					{
						$runIds[$point['runId']] = $point['runId'];
					}
				}
				foreach (array_chunk(array_values($runIds), self::READ_BATCH) as $chunk)
				{
					$changedOrder += $sheets->driverIdsByRun($chunk);
				}
			}

			yield $matcher->match($points, $passedStopIds, $changedOrder);
		}
	}

	/**
	 * Routing problems are calculated when the criteria ask for them.
	 */
	private function routingProblemIndex(FilterCriteria $criteria): ?RoutingProblemIndex
	{
		if (array_intersect(FilterSpec::ROUTING_PROBLEMS, $criteria->values(FilterSpec::FIELD_PROBLEM)) === [])
		{
			return null;
		}

		$mode = $this->routingMode();

		return $this->makeRoutingProblemIndex($mode === RoutingMode::Roads, $this->now(), $this->offset());
	}

	/**
	 * Only with the routing on.
	 */
	protected function makeRoutingProblemIndex(bool $byRoads, DateTime $now, int $offset): RoutingProblemIndex
	{
		return new RoutingProblemIndex(
			$byRoads,
			$now,
			$offset,
			$this->userId,
			new DayPlanInputReader(dispatcherId: $this->userId),
			places: new RouteStopAccess($this->dealReader(), $this->clientReader()),
		);
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	protected function visitActivityReader(): VisitActivityReader
	{
		return new VisitActivityReader();
	}

	protected function counterRepository(): DeliveryCounterRepository
	{
		return new DeliveryCounterRepository();
	}

	protected function zoneRepository(): ZoneRepository
	{
		return new ZoneRepository();
	}

	protected function deliveryCounts(): DeliveryCounts
	{
		return new DeliveryCounts();
	}

	protected function dealReader(): DealReader
	{
		return new DealReader();
	}

	protected function clientReader(): ClientReader
	{
		return new ClientReader();
	}

	protected function userCards(): UserCards
	{
		return new UserCards();
	}

	/**
	 * Today in the time zone of the user.
	 */
	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + $this->offset());
	}

	/**
	 * Now in the time zone of the user.
	 */
	protected function now(): DateTime
	{
		return DateTime::createFromTimestamp(time() + $this->offset());
	}

	protected function offset(): int
	{
		return (int)\CTimeZone::GetOffset($this->userId);
	}

	/**
	 * The points read at most by a query.
	 */
	protected function pointPortion(): int
	{
		return self::POINT_PORTION;
	}

	/**
	 * @param list<int> $zoneIds
	 * @return list<StoredZone>|null the zones picked; null — no zone is picked, every place goes
	 */
	private function pickedZones(array $zoneIds): ?array
	{
		if ($zoneIds === [])
		{
			return null;
		}

		$picked = array_fill_keys($zoneIds, true);

		return array_values(array_filter(
			$this->zoneRepository()->listAll(),
			static fn (array $zone): bool => isset($picked[$zone['id']]),
		));
	}

	/**
	 * @param list<SearchPoint> $points
	 * @param list<StoredZone> $zones
	 * @return list<SearchPoint>
	 */
	private function pickByZones(array $points, array $zones): array
	{
		$geometry = new ZoneGeometry();

		return array_values(array_filter(
			$points,
			fn (array $point): bool => $point['latitude'] !== null
				&& $point['longitude'] !== null
				&& $this->isInAnyZone($geometry, $zones, $point['latitude'], $point['longitude'])
			,
		));
	}

	/**
	 * @param list<StoredZone> $zones
	 */
	private function isInAnyZone(ZoneGeometry $geometry, array $zones, float $lat, float $lon): bool
	{
		foreach ($zones as $zone)
		{
			$box = $zone['bbox'];
			/** @var list<list<array{float|int, float|int}>> $parts saved by the zone command after validation */
			$parts = $zone['parts'];
			if (
				$lat >= $box['minLat'] && $lat <= $box['maxLat'] && $lon >= $box['minLon'] && $lon <= $box['maxLon']
				&& $geometry->contains($parts, $lat, $lon)
			)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<SearchPoint> $points a portion
	 * @return list<string> a date for each point of the portion the search found
	 */
	private function findDates(array $points, string $text): array
	{
		$split = $this->splitByText($points, $text);
		$matched = $this->withReadableDeals([...$split['byDeal'], ...$this->pickByClient($split['byClient'], $text)]);

		return [...$split['found'], ...array_column($matched, 'date')];
	}

	/**
	 * The address and the driver of a point are looked at here. The number of the deal and the client find a point only
	 * when the user can read the deal, so those points are kept for the check of the rights.
	 *
	 * @param list<SearchPoint> $points
	 * @return array{found: list<string>, byDeal: list<PointMark>, byClient: array<string, array<int, list<PointMark>>>}
	 *     found — the dates of the points the address or the driver found; byDeal — the points the number of
	 *     the deal found; byClient — type => client id => the points left
	 */
	private function splitByText(array $points, string $text): array
	{
		$driverIds = array_values(array_unique(array_filter(array_column($points, 'driverId'), 'is_int')));
		$cards = $driverIds === [] ? [] : $this->userCards()->get($driverIds);
		$number = str_starts_with($text, self::DEAL_NUMBER_SIGN) ? substr($text, 1) : $text;

		$split = ['found' => [], 'byDeal' => [], 'byClient' => []];
		foreach ($points as $point)
		{
			$driverName = $point['driverId'] === null ? null : $cards[$point['driverId']]['name'] ?? null;
			$mark = ['date' => $point['date'], 'dealId' => $point['dealId']];
			if ($this->contains($point['address'], $text) || $this->contains($driverName, $text))
			{
				$split['found'][] = $point['date'];
			}
			elseif ($this->contains((string)$point['dealId'], $number))
			{
				$split['byDeal'][] = $mark;
			}
			else
			{
				$split['byClient'][$point['clientType']][$point['clientId']][] = $mark;
			}
		}

		return $split;
	}

	/**
	 * The points whose client CRM finds by the name among the clients of these points; the clients found are named,
	 * and the full name holds the search as the day shows it.
	 *
	 * @param array<string, array<int, list<PointMark>>> $byClient type => client id => the points
	 * @return list<PointMark>
	 */
	private function pickByClient(array $byClient, string $text): array
	{
		$clientReader = $this->clientReader();
		$found = [];
		foreach ([ClientReader::TYPE_COMPANY, ClientReader::TYPE_CONTACT] as $type)
		{
			if (!isset($byClient[$type]))
			{
				continue;
			}

			$candidateIds = $clientReader->idsByName($this->userId, $type, $text, array_keys($byClient[$type]));
			foreach (array_chunk($candidateIds, self::READ_BATCH) as $chunk)
			{
				foreach ($clientReader->names($this->userId, $type, $chunk) as $clientId => $name)
				{
					if ($this->contains($name, $text))
					{
						array_push($found, ...($byClient[$type][$clientId] ?? []));
					}
				}
			}
		}

		return $found;
	}

	/**
	 * @param list<PointMark> $marks
	 * @return list<PointMark> the points whose deal the user can read
	 */
	private function withReadableDeals(array $marks): array
	{
		$deals = [];
		foreach (array_chunk(array_values(array_unique(array_column($marks, 'dealId'))), self::READ_BATCH) as $ids)
		{
			$deals += $this->dealReader()->byIds($this->userId, $ids);
		}

		return array_values(array_filter(
			$marks,
			static fn (array $mark): bool => !($deals[$mark['dealId']]['restricted'] ?? true),
		));
	}

	/**
	 * @param array<string, int> $counts 'Y-m-d' => number of the points found
	 * @param list<string> $dates a date for each point found
	 * @return array<string, int>
	 */
	private function countDates(array $counts, array $dates): array
	{
		foreach ($dates as $date)
		{
			$counts[$date] = ($counts[$date] ?? 0) + 1;
		}

		return $counts;
	}

	/**
	 * @return string the search in lower case without the spaces around it; empty when it is too short to search
	 */
	private function normalize(string $query): string
	{
		$text = mb_strtolower(trim($query));

		return mb_strlen($text) >= self::QUERY_MIN_LENGTH ? $text : '';
	}

	private function contains(?string $value, string $text): bool
	{
		return $text !== '' && $value !== null && str_contains(mb_strtolower($value), $text);
	}

	/**
	 * @param array $values
	 * @return list<int> unique and positive
	 */
	private function readIds(array $values): array
	{
		return array_values(array_unique(array_filter(
			array_map('intval', array_filter($values, 'is_scalar')),
			static fn (int $id): bool => $id > 0,
		)));
	}
}
