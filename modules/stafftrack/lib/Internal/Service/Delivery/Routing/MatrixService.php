<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery\Routing;

use Bitrix\Main\Application;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\MatrixRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RouteBaseRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;

/**
 * The travel matrix of a date by roads (PRD Р2, Д-8, Д-9, Д-15): the first opening of a date asks OSRM the square of
 * its places, a new place only its row and its column, and the date keeps what came. A place is its coordinates to
 * six digits ({@see PlaceKey}), so a stop or a base moved is a new place. When OSRM misses, a date without a matrix
 * goes by the straight line and a date with one keeps the new places pending; either way the date gets one background
 * retry ({@see MatrixRetry}).
 *
 * @phpstan-import-type RouteBaseRow from RouteBaseRepository
 * @phpstan-type Ensured array{
 *     matrix: ?StoredMatrix, pendingKeys: list<string>, straight: bool, inProgress?: true, version?: string,
 * }
 */
class MatrixService
{
	use WithTravelMode;

	/** Over this many places a date goes by the straight line and is not asked (Д-9). */
	public const MAX_PLACES = 300;
	/** Seconds the request of a logist waits for the matrix. */
	public const DEADLINE_SECONDS = 3;

	private const MODULE_ID = 'stafftrack';
	private const DATE_FORMAT = 'Y-m-d';

	public function __construct(
		private readonly RoutingGateway $gateway = new RoutingGateway(),
		private readonly MatrixRepository $repository = new MatrixRepository(),
		private readonly ?MatrixRetry $retry = new MatrixRetry(),
	)
	{
	}

	/**
	 * The places of the matrix of a date (Б3): the stops on the map, the bases that take part in the routes and the
	 * places of the bases the issued routes were issued with, which differ from the bases once a base is edited.
	 *
	 * @param iterable<array{latitude: ?float, longitude: ?float}> $stops
	 * @param iterable<array{latitude: float, longitude: float, mode: BaseMode}> $bases
	 * @param array<int, list<RouteBaseRow>> $snapshots the rows of the issued routes by driver
	 * @return array<string, array{float, float}> [latitude, longitude] by the key of the place
	 */
	public static function placesOf(iterable $stops, iterable $bases, array $snapshots): array
	{
		$places = [];
		foreach ($stops as $stop)
		{
			if ($stop['latitude'] !== null && $stop['longitude'] !== null)
			{
				$places[PlaceKey::of($stop['latitude'], $stop['longitude'])] = [$stop['latitude'], $stop['longitude']];
			}
		}

		foreach ($bases as $base)
		{
			if ($base['mode'] !== BaseMode::Ignored)
			{
				$places[PlaceKey::of($base['latitude'], $base['longitude'])] = [$base['latitude'], $base['longitude']];
			}
		}

		foreach ($snapshots as $rows)
		{
			foreach ($rows as $row)
			{
				$places[PlaceKey::of($row['latitude'], $row['longitude'])] = [$row['latitude'], $row['longitude']];
			}
		}

		return $places;
	}

	/**
	 * @param array<string, array{float, float}> $places
	 * @param list<string> $modes
	 * @return array<string, Ensured>
	 */
	public function ensureForModes(
		Date $date,
		array $places,
		array $modes,
		int $deadlineSeconds,
		bool $retryRoads = false,
	): array
	{
		$started = $this->seconds();
		$remaining = $deadlineSeconds;
		$results = [];
		foreach (array_unique($modes) as $mode)
		{
			$service = $this->forMode($mode);
			$result = $service->ensure($date, $places, $remaining, $retryRoads);
			if ($deadlineSeconds > 0 && $remaining === 0 && $result['pendingKeys'] !== [])
			{
				$repository = $this->repository->forMode($mode);
				if ($repository->tryLock($date))
				{
					$repository->unlock($date);
					$this->retry?->forMode($mode)->schedule($date, $places);
				}
				else
				{
					$result['inProgress'] = true;
				}
				$result['straight'] = $result['matrix'] === null;
			}
			$results[$mode] = $result;
			$remaining = max(0, $deadlineSeconds - (int)ceil($this->seconds() - $started));
		}

		return $results;
	}

	/**
	 * @param array<string, list<string>> $modesByDate
	 * @return \Generator<string, array<string, StoredMatrix>> stored matrices by date in ascending order
	 */
	public function eachStoredForDates(array $modesByDate): \Generator
	{
		ksort($modesByDate, SORT_STRING);
		$datesByMode = [];
		foreach ($modesByDate as $dateKey => $modes)
		{
			$date = new Date($dateKey, self::DATE_FORMAT);
			foreach ($modes as $mode)
			{
				$datesByMode[$mode][] = $date;
			}
		}
		$readers = [];
		foreach ($datesByMode as $mode => $dates)
		{
			$readers[$mode] = $this->repository->forMode($mode)->eachStoredForDates($dates);
		}
		foreach ($modesByDate as $dateKey => $modes)
		{
			$matrices = [];
			foreach ($modes as $mode)
			{
				$rows = $readers[$mode];
				while ($rows->valid() && $rows->key() < $dateKey)
				{
					$rows->next();
				}
				if ($rows->key() === $dateKey)
				{
					$matrices[$mode] = $rows->current();
				}
			}

			yield $dateKey => $matrices;
		}
	}

	/**
	 * @param array<string, array{float, float}> $places
	 * @return Ensured
	 */
	public function fromStored(?StoredMatrix $stored, array $places): array
	{
		if (count($places) > self::MAX_PLACES)
		{
			return $this->straight();
		}

		$newKeys = $this->missingKeys($stored, $places);

		return [
			'matrix' => $newKeys === [] ? ($stored ?? new StoredMatrix([], [], [])) : $stored,
			'pendingKeys' => $newKeys,
			'straight' => false,
		];
	}

	/**
	 * @param list<string> $modes
	 * @param list<string>|null $requiredPlaces
	 * @return array<string, string> content version by profile
	 */
	public function storedVersions(Date $date, array $modes, ?array $requiredPlaces = null): array
	{
		return $this->repository->versions($date, $modes, $requiredPlaces);
	}

	/**
	 * @param list<string> $placeKeys
	 * @return array{matrix: ?StoredMatrix, version: string}|null
	 */
	public function storedForPlaces(Date $date, string $mode, array $placeKeys): ?array
	{
		return $this->repository->forMode($mode)->getVersionedForPlaces($date, $placeKeys);
	}

	/**
	 * Gives the matrix of the date with every place it is asked for, asking OSRM what the date does not keep yet.
	 *
	 * @param array<string, array{float, float}> $places [latitude, longitude] by the key of the place
	 * @param int $deadlineSeconds how long OSRM may be waited for; 0 asks nothing and reads the date as it is
	 * @param bool $retryRoads an explicit recalculation or the background retry may use its own request budget
	 * @return Ensured `straight`: the date goes by the straight line; `pendingKeys`: the places whose time is not
	 *     counted yet, the rest of the date goes by `matrix`
	 */
	public function ensure(Date $date, array $places, int $deadlineSeconds, bool $retryRoads = false): array
	{
		if (count($places) > self::MAX_PLACES)
		{
			return $this->straight();
		}

		$repository = $this->repository->forMode($this->mode);
		$current = $repository->getVersionedForPlaces($date, null);
		$stored = $current['matrix'] ?? null;
		$result = $this->fromStored($stored, $places);
		$newKeys = $result['pendingKeys'];
		if ($newKeys === [] && $stored !== null && $current !== null)
		{
			$result['version'] = $current['version'];
		}
		if ($newKeys === [] || $deadlineSeconds <= 0)
		{
			return $result;
		}

		if (!$repository->tryLock($date))
		{
			$result = $stored === null
				? $this->straight()
				: ['matrix' => $stored, 'pendingKeys' => $newKeys, 'straight' => false]
			;

			return $result + ['inProgress' => true];
		}

		$version = null;
		try
		{
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				$current = $repository->getVersionedForPlaces($date, null);
				$stored = $current['matrix'] ?? null;
				$newKeys = $this->missingKeys($stored, $places);
				if ($newKeys === [] && $current !== null)
				{
					return ['matrix' => $stored, 'pendingKeys' => [], 'straight' => false, 'version' => $current['version']];
				}

				if (!$retryRoads && ($repository->retryUntil($date)?->getTimestamp() ?? 0) > time())
				{
					return $stored === null
						? $this->straight()
						: ['matrix' => $stored, 'pendingKeys' => $newKeys, 'straight' => false];
				}
			}
			finally
			{
				$pool->useMasterOnly(false);
			}
			$matrix = $stored === null
				? $this->askSquare($places, $deadlineSeconds)
				: $this->askNew($stored, $places, $newKeys, $deadlineSeconds)
			;
			if ($matrix !== null)
			{
				$version = $this->store($repository, $date, $matrix);
			}
		}
		finally
		{
			$repository->unlock($date);
		}

		if ($matrix === null)
		{
			$this->retry?->forMode($this->mode)->schedule($date, $places);

			return $stored === null
				? $this->straight()
				: ['matrix' => $stored, 'pendingKeys' => $newKeys, 'straight' => false]
			;
		}

		$result = ['matrix' => $matrix, 'pendingKeys' => [], 'straight' => false];
		if ($version !== null)
		{
			$result['version'] = $version;
			RunChangeNotifier::getInstance()->addViewDates($date);
		}

		return $result;
	}

	/**
	 * @param array<string, array{float, float}> $places
	 * @return list<string>
	 */
	private function missingKeys(?StoredMatrix $stored, array $places): array
	{
		$newKeys = [];
		foreach (array_keys($places) as $key)
		{
			$key = (string)$key;
			if ($stored === null || !$stored->has($key))
			{
				$newKeys[] = $key;
			}
		}

		return $newKeys;
	}

	/**
	 * @param array<string, array{float, float}> $places
	 */
	private function askSquare(array $places, int $deadlineSeconds): ?StoredMatrix
	{
		$keys = array_map('strval', array_keys($places));
		$count = count($keys);
		$result = $this->gateway->forMode($this->mode)->matrix(array_values($places), null, $deadlineSeconds);
		$block = $this->blockOf($result, $count, $count);
		if ($block === null)
		{
			return null;
		}

		$placesByKey = [];
		$seconds = [];
		$meters = [];
		foreach ($keys as $i => $from)
		{
			$placesByKey[$from] = $this->place($places[$from], $block->sourceSnaps[$i] ?? null);
			foreach ($keys as $j => $to)
			{
				$seconds[$from][$to] = $block->seconds[$i][$j];
				$meters[$from][$to] = $block->meters[$i][$j];
			}
		}

		return new StoredMatrix($placesByKey, $seconds, $meters);
	}

	/**
	 * Asks the row of the new places and then their column: the time of a way differs with its direction. The two
	 * calls share the deadline: the column gets the whole seconds the row left, none left is a miss. The matrix that
	 * comes has the places asked for, those of the date no longer asked for are left out.
	 *
	 * @param array<string, array{float, float}> $places
	 * @param list<string> $newKeys
	 */
	private function askNew(StoredMatrix $stored, array $places, array $newKeys, int $deadlineSeconds): ?StoredMatrix
	{
		$started = $this->seconds();
		$keys = array_map('strval', array_keys($places));
		$newPoints = array_map(static fn(string $key): array => $places[$key], $newKeys);
		$row = $this->blockOf(
			$this->gateway->forMode($this->mode)->matrix($newPoints, array_values($places), $deadlineSeconds),
			count($newKeys),
			count($keys),
		);
		if ($row === null)
		{
			return null;
		}

		// A part of a second spent is a whole one: the gateway waits whole seconds
		$remaining = $deadlineSeconds - (int)ceil($this->seconds() - $started);
		if ($remaining < 1)
		{
			return null;
		}

		$column = $this->blockOf(
			$this->gateway->forMode($this->mode)->matrix(array_values($places), $newPoints, $remaining),
			count($keys),
			count($newKeys),
		);
		if ($column === null)
		{
			return null;
		}

		$newIndex = array_flip($newKeys);
		$placesByKey = [];
		$seconds = [];
		$meters = [];
		foreach ($keys as $i => $from)
		{
			$placesByKey[$from] = isset($newIndex[$from])
				? $this->place($places[$from], $row->sourceSnaps[$newIndex[$from]] ?? null)
				: $stored->places[$from]
			;
			foreach ($keys as $j => $to)
			{
				if (isset($newIndex[$from]))
				{
					$seconds[$from][$to] = $row->seconds[$newIndex[$from]][$j];
					$meters[$from][$to] = $row->meters[$newIndex[$from]][$j];
				}
				elseif (isset($newIndex[$to]))
				{
					$seconds[$from][$to] = $column->seconds[$i][$newIndex[$to]];
					$meters[$from][$to] = $column->meters[$i][$newIndex[$to]];
				}
				else
				{
					$seconds[$from][$to] = $stored->seconds[$from][$to] ?? null;
					$meters[$from][$to] = $stored->meters[$from][$to] ?? null;
				}
			}
		}

		return new StoredMatrix($placesByKey, $seconds, $meters);
	}

	/**
	 * The clock the deadline is counted by, in seconds.
	 */
	protected function seconds(): float
	{
		return microtime(true);
	}

	/**
	 * @return MatrixBlock|null null when OSRM missed or answered a block of another size
	 */
	private function blockOf(Result $result, int $rows, int $columns): ?MatrixBlock
	{
		if (!$result->isSuccess())
		{
			return null;
		}

		$block = $result->getData()['block'] ?? null;
		if (
			!$block instanceof MatrixBlock
			|| !$this->hasSize($block->seconds, $rows, $columns)
			|| !$this->hasSize($block->meters, $rows, $columns)
		)
		{
			AddMessage2Log('MatrixService: the routing answered a matrix of another size', self::MODULE_ID);

			return null;
		}

		return $block;
	}

	/**
	 * @param array<mixed> $values
	 */
	private function hasSize(array $values, int $rows, int $columns): bool
	{
		if (count($values) !== $rows)
		{
			return false;
		}

		foreach ($values as $row)
		{
			if (!is_array($row) || count($row) !== $columns)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array{float, float} $coordinates
	 * @return array{lat: float, lon: float, snap: ?float}
	 */
	private function place(array $coordinates, ?float $snap): array
	{
		return ['lat' => (float)$coordinates[0], 'lon' => (float)$coordinates[1], 'snap' => $snap];
	}

	private function store(MatrixRepository $repository, Date $date, StoredMatrix $matrix): ?string
	{
		try
		{
			return $repository->save($date, $matrix);
		}
		catch (\Throwable $exception)
		{
			AddMessage2Log(
				'MatrixService: ' . $exception::class . ' at ' . $exception->getFile() . ':' . $exception->getLine(),
				self::MODULE_ID,
			);

			return null;
		}
	}

	/**
	 * @return Ensured
	 */
	private function straight(): array
	{
		return ['matrix' => null, 'pendingKeys' => [], 'straight' => true];
	}
}
