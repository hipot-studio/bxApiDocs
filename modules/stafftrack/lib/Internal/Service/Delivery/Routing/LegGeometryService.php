<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Data\Cache;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\LegRepository;

/**
 * The road geometry of the legs of the routes (PRD Р31): a leg the date keeps is given at once, the missing ones are
 * asked from OSRM in routes along the neighbouring missing legs, at most once in two seconds for a driver, and the
 * date keeps what came. A leg without geometry yet is drawn straight. The daily cleanup of the legs is
 * {@see RoutingCleanup}.
 */
class LegGeometryService
{
	use WithTravelMode;

	/** Seconds the request of a page waits for the routes of the missing legs, all of them together. */
	public const DEADLINE_SECONDS = 3;
	/** The cache that keeps the moment each driver was asked last: two seconds. */
	public const THROTTLE_CACHE_DIR = '/stafftrack/delivery_legs';

	private const THROTTLE_SECONDS = 2;
	/** The points of one route of OSRM at most. */
	private const MAX_ROUTE_POINTS = 100;
	private const MODULE_ID = 'stafftrack';
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(
		private readonly RoutingGateway $gateway = new RoutingGateway(),
		private readonly LegRepository $legs = new LegRepository(),
	)
	{
	}

	/**
	 * The legs of a chain of places: the neighbouring places, two neighbours at one place have no leg between them.
	 *
	 * @param list<string> $chain the keys of the places ({@see PlaceKey})
	 * @return list<string> the keys of the legs ({@see LegRepository::legKey()}), each once
	 */
	public static function legKeysOf(array $chain): array
	{
		return array_keys(self::pairsOf($chain));
	}

	/**
	 * The geometry of the legs of a chain of places of a driver.
	 *
	 * @param list<string> $chain the keys of the places in the order of the route ({@see PlaceKey})
	 * @return array<string, ?string> the encoded polyline by the key of the leg ({@see LegRepository::legKey()});
	 *     null — the leg has no geometry yet. Two neighbouring stops at one place have no leg between them.
	 */
	public function legsFor(Date $date, int $driverId, array $chain): array
	{
		return $this->legsForDrivers($date, [$this->mode => [$driverId => $chain]])[$driverId];
	}

	/**
	 * @param array<string, array<int, list<string>>> $chainsByMode chains by profile and driver
	 * @return array<int, array<string, ?string>> visible geometry by driver
	 */
	public function legsForDrivers(Date $date, array $chainsByMode, bool $storedOnly = false): array
	{
		return $this->legsForDriversWithDeferred($date, $chainsByMode, $storedOnly)['legsByDriver'];
	}

	/**
	 * @param array<string, array<int, list<string>>> $chainsByMode chains by profile and driver
	 * @param array<int, list<string>>|null $missingLegKeys missing leg keys by driver, preferred keys first
	 * @return array{legsByDriver: array<int, array<string, ?string>>, deferredDriverIds: list<int>,
	 *     resumeLegKeys?: array<int, string>}
	 */
	public function legsForDriversWithDeferred(
		Date $date,
		array $chainsByMode,
		bool $storedOnly = false,
		?array $missingLegKeys = null,
	): array
	{
		$result = [];
		$deferredDriverIds = [];
		$resumeLegKeys = [];
		$started = null;
		foreach ($chainsByMode as $mode => $chains)
		{
			$service = $this->forMode($mode);
			$pairsByDriver = [];
			$wanted = [];
			foreach ($chains as $driverId => $chain)
			{
				$pairs = self::pairsOf($chain);
				if (isset($missingLegKeys[$driverId]))
				{
					$pairs = array_intersect_key($pairs, array_fill_keys($missingLegKeys[$driverId], true));
				}
				$pairsByDriver[$driverId] = $pairs;
				$wanted += $pairs;
			}
			$repository = $this->legs->forMode($mode);
			$stored = $repository->listByKeys($date, array_keys($wanted));
			$missing = array_diff_key($wanted, $stored);
			if (!$storedOnly && $missing !== [])
			{
				$stored += $service->fillMissing(
					$date, $repository, $pairsByDriver, array_keys($missing), $stored, $started,
					$deferredDriverIds, $missingLegKeys, $resumeLegKeys,
				);
			}
			foreach ($pairsByDriver as $driverId => $pairs)
			{
				$legs = [];
				foreach ($pairs as $legKey => $_)
				{
					$legs[$legKey] = $stored[$legKey] ?? null;
				}
				$result[$driverId] = $legs;
			}
		}

		$geometry = ['legsByDriver' => $result, 'deferredDriverIds' => $deferredDriverIds];
		if ($resumeLegKeys !== [])
		{
			$geometry['resumeLegKeys'] = $resumeLegKeys;
		}

		return $geometry;
	}

	/**
	 * @param array<int, array<string, array{string, string, bool}>> $pairsByDriver
	 * @param list<string> $missingKeys
	 * @param array<string, string> $stored
	 * @param list<int> $deferredDriverIds
	 * @param array<int, list<string>>|null $missingLegKeys
	 * @param array<int, string> $resumeLegKeys
	 * @return array<string, string>
	 */
	private function fillMissing(
		Date $date,
		LegRepository $repository,
		array $pairsByDriver,
		array $missingKeys,
		array $stored,
		?float &$started,
		array &$deferredDriverIds,
		?array $missingLegKeys,
		array &$resumeLegKeys,
	): array
	{
		$locked = $repository->tryLock($date);
		try
		{
			// Another request may have stored the legs since the first read, including on another node.
			$available = $repository->listByKeysFromMaster($date, $missingKeys);
			$stored += $available;
			$fetched = [];
			foreach ($pairsByDriver as $driverId => $pairs)
			{
				if (array_diff_key($pairs, $stored, $fetched) === [])
				{
					continue;
				}

				$remaining = $started === null
					? self::DEADLINE_SECONDS
					: self::DEADLINE_SECONDS - (int)ceil($this->seconds() - $started)
				;
				if (!$locked || $remaining <= 0)
				{
					$deferredDriverIds[] = $driverId;
					continue;
				}

				if (!$this->isThrottled($date, $driverId))
				{
					$started ??= $this->seconds();
					[$polylines, $resume] = $this->fetch(
						$this->missingRuns($pairs, $stored + $fetched, $missingLegKeys[$driverId][0] ?? null),
						$started,
						$remaining,
						$missingLegKeys !== null,
					);
					$fetched += $polylines;
					if ($resume !== null)
					{
						$deferredDriverIds[] = $driverId;
						if ($missingLegKeys !== null)
						{
							$resumeLegKeys[$driverId] = $resume;
						}
					}
				}
			}
			if ($fetched !== [])
			{
				$this->keep($date, $fetched);
			}

			return $available + $fetched;
		}
		finally
		{
			if ($locked)
			{
				$repository->unlock($date);
			}
		}
	}

	/**
	 * @param array<string, array{string, string, bool}> $pairs
	 * @param array<string, string> $stored
	 * @return list<list<string>>
	 */
	private function missingRuns(array $pairs, array $stored, ?string $preferred): array
	{
		$runs = [];
		$run = [];
		// Continue from the leg itself: cache writes can change where a section starts between requests.
		$skip = $preferred !== null && isset($pairs[$preferred]);
		foreach ($pairs as $key => [$from, $to, $isNext])
		{
			if ($skip && $key !== $preferred)
			{
				continue;
			}
			$skip = false;
			if ($run !== [] && (isset($stored[$key]) || !$isNext || end($run) !== $from))
			{
				$runs[] = $run;
				$run = [];
			}
			if (!isset($stored[$key]))
			{
				if ($run === [])
				{
					$run[] = $from;
				}
				$run[] = $to;
			}
		}
		$runs[] = $run;

		return array_values(array_filter($runs));
	}

	/**
	 * @param list<string> $chain
	 * @return array<string, array{string, string, bool}> the places of each leg by its key, and whether the leg goes
	 *     on from the previous one
	 */
	private static function pairsOf(array $chain): array
	{
		$pairs = [];
		$previousTo = null;
		for ($i = 1, $count = count($chain); $i < $count; $i++)
		{
			$from = $chain[$i - 1];
			$to = $chain[$i];
			if ($from === $to || PlaceKey::coordinates($from) === null || PlaceKey::coordinates($to) === null)
			{
				$previousTo = null;

				continue;
			}

			$legKey = LegRepository::legKey($from, $to);
			if (isset($pairs[$legKey]))
			{
				// The leg is asked once: the next one starts a run of its own.
				$previousTo = null;

				continue;
			}

			$pairs[$legKey] = [$from, $to, $previousTo === $from];
			$previousTo = $to;
		}

		return $pairs;
	}

	/**
	 * The clock the deadline is counted by, in seconds.
	 */
	protected function seconds(): float
	{
		return microtime(true);
	}

	/**
	 * Asks the routes of the runs of the missing legs, a route of a hundred points at most, the next one starting where
	 * the previous one ends. The routes share the deadline: the next route gets the whole seconds the previous ones
	 * left. A failed section does not prevent fetching other sections unless the service is unavailable.
	 *
	 * @param list<list<string>> $runs
	 * @return array{array<string, string>, ?string} polylines by leg key and first leg of the section to resume
	 */
	private function fetch(array $runs, float $started, int $remaining, bool $canResume): array
	{
		$fetched = [];
		$startedWithShortBudget = $remaining < self::DEADLINE_SECONDS;
		foreach ($this->sections($runs) as $key => $points)
		{
			$retryWithBudget = $canResume || $startedWithShortBudget || $fetched !== [];
			if ($remaining < 1)
			{
				return [$fetched, $retryWithBudget ? $key : null];
			}

			[$legs, $failure] = $this->routeOf($points, $remaining);
			if ($failure === RoutingGateway::FAILURE_TIMEOUT)
			{
				if ($remaining < self::DEADLINE_SECONDS || !$canResume)
				{
					return [$fetched, $remaining < self::DEADLINE_SECONDS && $retryWithBudget ? $key : null];
				}

				// This section already had a full attempt. Its successors get their own budget.
				$remaining = 0;
				continue;
			}
			if ($failure === RoutingGateway::FAILURE_BUSY || $failure === RoutingGateway::FAILURE_UNAVAILABLE)
			{
				return [$fetched, null];
			}

			foreach ($legs as $i => $leg)
			{
				$polyline = $leg['polyline'] ?? null;
				if (is_string($polyline) && $polyline !== '')
				{
					$fetched[LegRepository::legKey($points[$i], $points[$i + 1])] = $polyline;
				}
			}

			// A part of a second spent is a whole one: the gateway waits whole seconds
			$remaining = self::DEADLINE_SECONDS - (int)ceil($this->seconds() - $started);
		}

		return [$fetched, null];
	}

	/**
	 * @param list<list<string>> $runs
	 * @return array<string, list<string>> sections by the key of their first leg
	 */
	private function sections(array $runs): array
	{
		$sections = [];
		foreach ($runs as $run)
		{
			for ($start = 0, $last = count($run) - 1; $start < $last; $start += self::MAX_ROUTE_POINTS - 1)
			{
				$key = LegRepository::legKey($run[$start], $run[$start + 1]);
				$sections[$key] = array_slice($run, $start, self::MAX_ROUTE_POINTS);
			}
		}

		return $sections;
	}

	/**
	 * @param list<string> $points
	 * @return array{list<array{meters?: mixed, seconds?: mixed, polyline?: mixed}>, ?string} legs and failure code
	 */
	private function routeOf(array $points, int $deadlineSeconds): array
	{
		$coordinates = array_map(static fn(string $key): array => PlaceKey::coordinates($key) ?? [0.0, 0.0], $points);
		$result = $this->gateway->forMode($this->mode)->route($coordinates, $deadlineSeconds);
		if (!$result->isSuccess())
		{
			$error = $result->getErrors()[0] ?? null;

			return [[], (string)($error?->getCode() ?? RoutingGateway::FAILURE_FAILED)];
		}

		$legs = $result->getData()['legs'] ?? null;
		if (!is_array($legs) || !array_is_list($legs) || count($legs) !== count($points) - 1)
		{
			return [[], RoutingGateway::FAILURE_FAILED];
		}

		return [$legs, null];
	}

	/**
	 * @param array<string, string> $polylines
	 */
	private function keep(Date $date, array $polylines): void
	{
		try
		{
			$this->legs->forMode($this->mode)->add($date, $polylines);
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'LegGeometryService: ' . $exception::class . ' at ' . $exception->getFile()
				. ':' . $exception->getLine(),
				self::MODULE_ID,
			);
		}
	}

	/**
	 * Whether the driver was asked for less than two seconds ago; if not, the driver is marked asked now.
	 */
	private function isThrottled(Date $date, int $driverId): bool
	{
		$cache = Cache::createInstance();
		$id = $date->format(self::DATE_FORMAT) . '.' . $driverId . '.' . $this->mode;
		if ($cache->initCache(self::THROTTLE_SECONDS, $id, self::THROTTLE_CACHE_DIR))
		{
			return true;
		}

		if ($cache->startDataCache())
		{
			$cache->endDataCache(['askedAt' => time()]);
		}

		return false;
	}
}
