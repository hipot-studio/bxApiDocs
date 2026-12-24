<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Filter;

use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Crm\ClientReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Integration\Crm\VisitActivityReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitFilterRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitProductRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ZoneRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Distribution\DriverAvailability;
use Bitrix\StaffTrack\Internal\Service\Delivery\DriverMarks;
use Bitrix\StaffTrack\Internal\Service\Delivery\PassedMatcher;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RoutingProblemIndex;
use Bitrix\StaffTrack\Internal\Service\Delivery\UserCards;
use Bitrix\StaffTrack\Internal\Service\Delivery\ZoneGeometry;

/**
 * Applies the same predicates to the points of a day and to portions of the calendar search.
 *
 * @phpstan-import-type FilterPoint from VisitFilterRepository
 * @phpstan-import-type DealOfStop from DealReader
 * @phpstan-import-type StoredZone from ZoneRepository
 */
final class VisitMatcher
{
	private const BATCH = 1000;
	private const DATE_FORMAT = 'Y-m-d';

	/** @var array<string, array<int, true>> */
	private array $unavailable = [];

	/** @var list<StoredZone>|null */
	private ?array $zones = null;

	/**
	 * @param array<int, list<int>> $changedSheets run ID => drivers whose sheet needs reissue today
	 * @param array<string, true> $issuedDates dates with a shared issued run, for visits without a stop
	 * @param RoutingProblemIndex|null $routing routing problems when requested by the filter
	 */
	public function __construct(
		private readonly int $userId,
		private readonly Date $today,
		private readonly FilterCriteria $criteria,
		private readonly array $changedSheets,
		private readonly DealReader $deals,
		private readonly ClientReader $clients,
		private readonly VisitActivityReader $activities,
		private readonly UserCards $cards,
		private readonly ZoneRepository $zoneRepository,
		private readonly array $issuedDates,
		private readonly VisitProductRepository $products = new VisitProductRepository(),
		private readonly DriverMarks $driverMarks = new DriverMarks(),
		private readonly DriverAvailability $driverAvailability = new DriverAvailability(),
		private readonly ?RoutingProblemIndex $routing = null,
	)
	{
	}

	/**
	 * @param list<FilterPoint> $points
	 * @param list<int>|null $passedStopIds day matches use the actual day marks; calendar matches load them in batches
	 * @param array<int, list<int>> $changedOrder run ID => drivers whose issued sheet changed
	 * @return list<FilterPoint>
	 */
	public function match(array $points, ?array $passedStopIds, array $changedOrder): array
	{
		$points = array_values(array_filter($points, $this->matchesState(...)));
		$checked = $this->criteria->values(FilterSpec::FIELD_CHECKIN);
		$problem = $this->criteria->values(FilterSpec::FIELD_PROBLEM);
		$crmFields = $this->criteria->values(FilterSpec::FIELD_COMPANY) !== []
			|| $this->criteria->values(FilterSpec::FIELD_CONTACT) !== []
			|| $this->criteria->values(FilterSpec::FIELD_DEAL) !== []
			|| $this->criteria->values(FilterSpec::FIELD_RESPONSIBLE) !== []
			|| $this->criteria->product !== null;
		$matchDeleted = in_array(FilterSpec::PROBLEM_ACTIVITY_DELETED, $problem, true);
		$query = $this->criteria->query;
		$routing = array_intersect(FilterSpec::ROUTING_PROBLEMS, $problem) === [] ? null : $this->routing;
		$usesPlace = $routing !== null
			|| $query !== null
			|| $checked !== []
			|| $this->criteria->values(FilterSpec::FIELD_ZONE) !== []
			|| $this->criteria->values(FilterSpec::FIELD_SLOT) !== []
			|| in_array(FilterSpec::PROBLEM_OUTSIDE_ZONES, $problem, true)
			|| in_array(FilterSpec::PROBLEM_NO_DRIVERS, $problem, true);
		$driverNames = $query === null ? [] : $this->cards->get($this->ids($points, 'driverId'));
		$needDeal = array_values(array_filter(
			$points,
			fn (array $point): bool => $crmFields || $matchDeleted || ($usesPlace && $point['visitId'] === null)
				|| ($query !== null && !$this->matchesPlaceOrDriver($point, $driverNames, $query)),
		));
		$deals = $this->readDeals($needDeal);
		$clients = $this->readClients($needDeal, $deals);
		$products = $this->criteria->product === null ? [] : $this->readProducts($needDeal, $deals);
		$preselected = [];
		$routingPoints = [];

		foreach ($points as $point)
		{
			$deal = $deals[$point['dealId']] ?? null;
			$clientNames = $clients[$point['clientType']] ?? [];
			$clientName = $clientNames[$point['clientId']] ?? null;
			$canReadPlace = $point['visitId'] !== null || ($deal !== null && $clientName !== null);
			if (!$canReadPlace)
			{
				$point['address'] = '';
				$point['latitude'] = $point['longitude'] = null;
				$point['windowFrom'] = $point['windowTo'] = null;
			}
			$zones = $this->zonesOf($point);
			if (!$this->matchesPlace($point, $zones))
			{
				continue;
			}

			$crmText = $query !== null && !$this->matchesPlaceOrDriver($point, $driverNames, $query);
			if ($crmText && ($deal === null || !$this->matchesCrmText($point, $deal, $clientName, $query)))
			{
				continue;
			}
			if ($crmFields && (
				$deal === null || !$this->matchesCrmFields($point, $deal, $clients, $products[$point['visitId']] ?? [])
			))
			{
				continue;
			}

			if ($checked !== [] && !$this->canHaveCheckin($point))
			{
				continue;
			}

			$preselected[] = [$point, $zones, $canReadPlace, $deal !== null, $crmFields || $crmText];
			if ($routing !== null && $canReadPlace && $point['stopId'] !== null)
			{
				$routingPoints[] = $point;
			}
		}

		$routingCodes = $routingPoints === [] ? [] : $routing?->forPoints($routingPoints, $problem) ?? [];
		$matchClosed = in_array(FilterSpec::PROBLEM_ACTIVITY_CLOSED, $problem, true);
		$matchingActivities = [];
		$closedCandidates = [];
		$candidates = [];
		foreach ($preselected as [$point, $zones, $canReadPlace, $canReadDeal, $matchCrmActivity])
		{
			$matchesProblem = $this->matchesProblem(
				$point,
				$zones,
				$problem,
				$canReadDeal,
				$this->hasChangedSheet($point, $changedOrder),
				$canReadPlace && $point['stopId'] !== null ? ($routingCodes[$point['stopId']] ?? []) : [],
			);
			$activityId = $point['isDeleted'] ? null : $point['activityId'];
			$closedCandidate = $matchClosed && !$matchesProblem ? $activityId : null;
			if (!$matchesProblem && $closedCandidate === null)
			{
				continue;
			}

			// A deleted activity has no live CRM row. The owning deal protects its metadata.
			$activityInContext = $matchCrmActivity ? $activityId : null;
			if ($activityInContext !== null)
			{
				$matchingActivities[$activityInContext] = $point['dealId'];
			}
			if ($closedCandidate !== null)
			{
				$closedCandidates[$closedCandidate] = true;
			}

			$candidates[] = [$point, $activityInContext, $closedCandidate];
		}

		$readable = $this->activities->linkedVisitIds($matchingActivities);
		$recycleCandidates = [];
		foreach ($candidates as [$point, $activityInContext])
		{
			if (
				$activityInContext !== null
				&& $point['isIssued']
				&& $point['isCancelled']
				&& !isset($readable[$activityInContext])
			)
			{
				$recycleCandidates[$activityInContext] = $activityInContext;
			}
		}
		$recycled = $this->activities->recycledByIds(array_values($recycleCandidates));
		$closed = $this->activities->closedVisitIds($this->userId, array_keys($closedCandidates));
		$matched = [];
		foreach ($candidates as [$point, $activityInContext, $closedCandidate])
		{
			if ($activityInContext !== null && !isset($readable[$activityInContext]) && !isset($recycled[$activityInContext]))
			{
				continue;
			}
			if ($closedCandidate === null || isset($closed[$closedCandidate]))
			{
				$matched[] = $point;
			}
		}

		return $checked === [] ? $matched : $this->matchCheckins($matched, $passedStopIds, $checked);
	}

	/** @param FilterPoint $point */
	private function matchesState(array $point): bool
	{
		$driverId = $point['driverId'];
		$issued = $point['isIssued'];
		$status = $point['deliveryStatus'];
		$live = !$point['isDeleted'] && !$point['isCancelled'];
		$unmarked = $issued && $status === null && $live && $point['visitId'] !== null;
		$step = $this->criteria->values(FilterSpec::FIELD_STEP);
		$steps = match ($status)
		{
			StopRepository::DELIVERY_STATUS_DELIVERED => [FilterSpec::STEP_DELIVERED],
			StopRepository::DELIVERY_STATUS_NOT_DELIVERED => [FilterSpec::STEP_FAILED],
			default => $issued ? [FilterSpec::STEP_ISSUED] : [],
		};
		if (!$issued && !$point['isDeleted'] && isset($this->issuedDates[$point['date']]))
		{
			$steps[] = FilterSpec::STEP_UNISSUED_AFTER_ISSUE;
		}
		if ($point['isCancelled'] && $status === null)
		{
			$steps[] = FilterSpec::STEP_CANCELLED;
		}
		if ($live)
		{
			if ($unmarked)
			{
				$steps[] = FilterSpec::STEP_AWAITING_MARKS;
			}
			if ($driverId === null && !$issued && $status === null)
			{
				$steps[] = FilterSpec::STEP_UNASSIGNED;
			}
			if ($driverId !== null && ((!$issued && $status === null) || $this->hasChangedSheet($point, $this->changedSheets)))
			{
				$steps[] = FilterSpec::STEP_AWAITING_ISSUE;
			}
		}
		$assignment = $driverId === null
			? null
			: ($point['isPinned'] ? FilterSpec::ASSIGN_MANUAL : FilterSpec::ASSIGN_AUTO);

		return (!$this->criteria->unmarked || $unmarked)
			&& ($step === [] || array_intersect($step, $steps) !== [])
			&& $this->includes(FilterSpec::FIELD_DRIVER, $driverId ?? FilterSpec::VALUE_NONE)
			&& $this->includes(FilterSpec::FIELD_ASSIGN_METHOD, $assignment);
	}

	/**
	 * @param FilterPoint $point
	 * @param array<int, list<int>> $changedSheets
	 */
	private function hasChangedSheet(array $point, array $changedSheets): bool
	{
		return $point['isIssued']
			&& $point['runId'] !== null
			&& in_array($point['driverId'], $changedSheets[$point['runId']] ?? [], true);
	}

	/**
	 * @param FilterPoint $point
	 * @param list<StoredZone> $zones
	 */
	private function matchesPlace(array $point, array $zones): bool
	{
		$selectedZones = $this->criteria->values(FilterSpec::FIELD_ZONE);
		if ($selectedZones !== [])
		{
			$zoneIds = array_column($zones, 'id');
			if ($zoneIds === [] && $point['latitude'] !== null && $point['longitude'] !== null)
			{
				$zoneIds[] = FilterSpec::VALUE_OUTSIDE;
			}
			if (array_intersect($selectedZones, $zoneIds) === [])
			{
				return false;
			}
		}
		$slots = $this->criteria->values(FilterSpec::FIELD_SLOT);
		if ($slots === [])
		{
			return true;
		}
		if ($point['windowFrom'] === null && $point['windowTo'] === null)
		{
			return false;
		}

		foreach ($slots as $slot)
		{
			if (preg_match('/^(\d{1,4})-(\d{1,4})$/D', $slot, $parts) !== 1)
			{
				continue;
			}
			$from = (int)$parts[1];
			$to = (int)$parts[2];
			if ($from < $to && $to <= 1440 && ($point['windowFrom'] ?? 0) < $to && ($point['windowTo'] ?? 1440) > $from)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param FilterPoint $point
	 * @return list<StoredZone>
	 */
	private function zonesOf(array $point): array
	{
		$lat = $point['latitude'];
		$lon = $point['longitude'];
		$problems = $this->criteria->values(FilterSpec::FIELD_PROBLEM);
		if (
			$lat === null
			|| $lon === null
			|| (
				$this->criteria->values(FilterSpec::FIELD_ZONE) === []
				&& !in_array(FilterSpec::PROBLEM_OUTSIDE_ZONES, $problems, true)
				&& !in_array(FilterSpec::PROBLEM_NO_DRIVERS, $problems, true)
			)
		)
		{
			return [];
		}

		$geometry = new ZoneGeometry();
		$zones = [];
		foreach ($this->zones ??= $this->zoneRepository->listAll() as $zone)
		{
			$box = $zone['bbox'];
			/** @var list<list<array{float|int, float|int}>> $parts */
			$parts = $zone['parts'];
			if (
				$lat >= $box['minLat'] && $lat <= $box['maxLat'] && $lon >= $box['minLon'] && $lon <= $box['maxLon']
				&& $geometry->contains($parts, $lat, $lon)
			)
			{
				$zones[] = $zone;
			}
		}

		return $zones;
	}

	/**
	 * @param FilterPoint $point
	 * @param list<StoredZone> $zones
	 * @param list<string> $problems
	 * @param list<string> $routingCodes the problems of a stop whose place is visible
	 */
	private function matchesProblem(
		array $point,
		array $zones,
		array $problems,
		bool $canReadDeal,
		bool $changedOrder,
		array $routingCodes,
	): bool
	{
		if ($problems === [])
		{
			return true;
		}

		foreach ($problems as $problem)
		{
			$matches = match ($problem)
			{
				FilterSpec::PROBLEM_ACTIVITY_DELETED => $canReadDeal && $point['isDeleted'],
				FilterSpec::PROBLEM_ORDER_CHANGED => $changedOrder,
				FilterSpec::PROBLEM_ADDRESS_NOT_FOUND => $point['visitId'] !== null
					&& ($point['latitude'] === null || $point['longitude'] === null),
				FilterSpec::PROBLEM_OUTSIDE_ZONES => $point['latitude'] !== null
					&& $point['longitude'] !== null && $zones === [],
				FilterSpec::PROBLEM_NO_DRIVERS => $zones !== [] && !$point['isDeleted'] && !$point['isCancelled']
					&& $point['driverId'] === null && !$this->hasAvailableDriver($zones, $point['date']),
				FilterSpec::PROBLEM_LATE,
				FilterSpec::PROBLEM_AFTER_DAY_END,
				FilterSpec::PROBLEM_FAR_FROM_ROAD => !$point['isDeleted'] && !$point['isCancelled']
					&& in_array($problem, $routingCodes, true),
				default => false,
			};
			if ($matches)
			{
				return true;
			}
		}

		return false;
	}

	/** @param list<StoredZone> $zones */
	private function hasAvailableDriver(array $zones, string $date): bool
	{
		if (!isset($this->unavailable[$date]))
		{
			$all = [];
			foreach ($this->zones ?? [] as $zone)
			{
				foreach ($zone['driverIds'] as $driverId)
				{
					$all[$driverId] = $driverId;
				}
			}
			$this->unavailable = [
				$date => $this->driverAvailability->unavailableOn(array_values($all), new Date($date, self::DATE_FORMAT)),
			];
		}

		foreach ($zones as $zone)
		{
			foreach ($zone['driverIds'] as $driverId)
			{
				if (!isset($this->unavailable[$date][$driverId]))
				{
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param FilterPoint $point
	 * @param array<int, array{id: int, name: string, avatar: string}> $drivers
	 */
	private function matchesPlaceOrDriver(array $point, array $drivers, string $query): bool
	{
		return ($point['visitId'] !== null && $this->contains($point['address'], $query))
			|| $this->contains($drivers[$point['driverId']]['name'] ?? null, $query);
	}

	/**
	 * @param FilterPoint $point
	 * @param DealOfStop $deal
	 */
	private function matchesCrmText(array $point, array $deal, ?string $clientName, string $query): bool
	{
		$number = ltrim($query, '#');
		$number = trim($number);

		return (preg_match('/^[0-9]+$/D', $number) === 1 && str_contains((string)$point['dealId'], $number))
			|| $this->contains($deal['title'], $query)
			|| $this->contains($clientName, $query)
			|| ($point['visitId'] === null && $clientName !== null && $this->contains($point['address'], $query));
	}

	/**
	 * @param FilterPoint $point
	 * @param DealOfStop $deal
	 * @param array<string, array<int, string>> $clients
	 * @param list<string> $productNames
	 */
	private function matchesCrmFields(array $point, array $deal, array $clients, array $productNames): bool
	{
		$company = $deal['companyId'];
		$contact = $deal['contactId'];
		if (
			!$this->includes(FilterSpec::FIELD_DEAL, $point['dealId'])
			|| !$this->includes(FilterSpec::FIELD_RESPONSIBLE, $deal['assignedById'])
			|| !$this->includes(
				FilterSpec::FIELD_COMPANY,
				isset($clients[ClientReader::TYPE_COMPANY][$company]) ? $company : null,
			)
			|| !$this->includes(
				FilterSpec::FIELD_CONTACT,
				isset($clients[ClientReader::TYPE_CONTACT][$contact]) ? $contact : null,
			)
		)
		{
			return false;
		}

		$product = $this->criteria->product;
		if ($product === null)
		{
			return true;
		}
		foreach ($productNames as $name)
		{
			if ($this->contains($name, $product))
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<FilterPoint> $points
	 * @return array<int, DealOfStop>
	 */
	private function readDeals(array $points): array
	{
		$deals = [];
		foreach (array_chunk($this->ids($points, 'dealId'), self::BATCH) as $chunk)
		{
			$deals += $this->deals->byIds($this->userId, $chunk);
		}

		return array_filter($deals, static fn (array $deal): bool => !$deal['restricted']);
	}

	/**
	 * @param list<FilterPoint> $points
	 * @param array<int, DealOfStop> $deals
	 * @return array<string, array<int, string>>
	 */
	private function readClients(array $points, array $deals): array
	{
		$ids = [];
		foreach ($points as $point)
		{
			if (isset($deals[$point['dealId']]) && ($this->criteria->query !== null || $point['visitId'] === null))
			{
				$ids[$point['clientType']][$point['clientId']] = $point['clientId'];
			}
		}
		foreach ([ClientReader::TYPE_COMPANY => 'companyId', ClientReader::TYPE_CONTACT => 'contactId'] as $type => $key)
		{
			$field = $type === ClientReader::TYPE_COMPANY ? FilterSpec::FIELD_COMPANY : FilterSpec::FIELD_CONTACT;
			$selected = $this->criteria->values($field);
			if ($selected !== [])
			{
				foreach (array_intersect($this->ids(array_values($deals), $key), $selected) as $id)
				{
					$ids[$type][$id] = $id;
				}
			}
		}

		$clients = [];
		foreach ([ClientReader::TYPE_COMPANY, ClientReader::TYPE_CONTACT] as $type)
		{
			$clients[$type] = [];
			foreach (array_chunk(array_values($ids[$type] ?? []), self::BATCH) as $chunk)
			{
				$clients[$type] += $this->clients->names($this->userId, $type, $chunk);
			}
		}

		return $clients;
	}

	/**
	 * @param list<FilterPoint> $points
	 * @param array<int, DealOfStop> $deals
	 * @return array<int, list<string>>
	 */
	private function readProducts(array $points, array $deals): array
	{
		$points = array_filter($points, static fn (array $point): bool => isset($deals[$point['dealId']]));
		$names = [];
		foreach (array_chunk($this->ids(array_values($points), 'visitId'), self::BATCH) as $chunk)
		{
			foreach ($this->products->listByVisits($chunk) as $visitId => $products)
			{
				$names[$visitId] = array_column($products, 'name');
			}
		}

		return $names;
	}

	/** @param FilterPoint $point */
	private function canHaveCheckin(array $point): bool
	{
		return $point['isIssued'] && $point['driverId'] !== null
			&& $point['latitude'] !== null && $point['longitude'] !== null
			&& $point['date'] <= $this->today->format(self::DATE_FORMAT);
	}

	/**
	 * @param list<FilterPoint> $points all applicable
	 * @param list<int>|null $passed
	 * @param list<string> $selected
	 * @return list<FilterPoint>
	 */
	private function matchCheckins(array $points, ?array $passed, array $selected): array
	{
		$passed = $passed === null ? $this->passed($points) : array_fill_keys($passed, true);

		return array_values(array_filter(
			$points,
			static fn (array $point): bool => in_array(
				isset($passed[$point['stopId']]) ? FilterSpec::CHECKIN_YES : FilterSpec::CHECKIN_NO,
				$selected,
				true,
			),
		));
	}

	/**
	 * @param list<FilterPoint> $points all applicable
	 * @return array<int, true>
	 */
	private function passed(array $points): array
	{
		$byDate = [];
		foreach ($points as $point)
		{
			if ($point['driverId'] !== null)
			{
				$byDate[$point['date']][$point['driverId']][] = $point;
			}
		}
		$passed = [];
		$matcher = new PassedMatcher();
		$driverIdsByDate = array_map('array_keys', $byDate);
		foreach ($this->driverMarks->readForDates($driverIdsByDate) as $date => $marksByDriver)
		{
			foreach ($marksByDriver as $driverId => $marks)
			{
				foreach ($byDate[$date][$driverId] as $point)
				{
					if ($point['stopId'] !== null && $point['latitude'] !== null && $point['longitude'] !== null
						&& $matcher->isPassed($point['latitude'], $point['longitude'], $marks))
					{
						$passed[$point['stopId']] = true;
					}
				}
			}
		}

		return $passed;
	}

	private function includes(string $field, string|int|null $value): bool
	{
		$values = $this->criteria->values($field);

		return $values === [] || ($value !== null && in_array((string)$value, $values, true));
	}

	private function contains(?string $text, string $needle): bool
	{
		return $text !== null && str_contains(mb_strtolower($text), $needle);
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<int>
	 */
	private function ids(array $rows, string $key): array
	{
		return array_values(array_unique(array_filter(array_column($rows, $key), 'is_int')));
	}
}
