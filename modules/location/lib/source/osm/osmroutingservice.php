<?php

namespace Bitrix\Location\Source\Osm;

use Bitrix\Location\Geometry\Type\Point;
use Bitrix\Location\Infrastructure\Service\LoggerService;
use Bitrix\Location\Routing\Capabilities;
use Bitrix\Location\Routing\ISourceRoutingService;
use Bitrix\Location\Routing\Matrix;
use Bitrix\Location\Routing\MatrixOptions;
use Bitrix\Location\Routing\MatrixResult;
use Bitrix\Location\Routing\OptimizationPlan;
use Bitrix\Location\Routing\OptimizationProblem;
use Bitrix\Location\Routing\OptimizationResult;
use Bitrix\Location\Routing\OptimizeOptions;
use Bitrix\Location\Routing\PolylineCodec;
use Bitrix\Location\Routing\Route;
use Bitrix\Location\Routing\RouteLeg;
use Bitrix\Location\Routing\RouteOptions;
use Bitrix\Location\Routing\RouteResult;
use Bitrix\Location\Routing\RoutingErrorCode;
use Bitrix\Location\Routing\ShipmentStep;
use Bitrix\Location\Routing\Transport\IRoutingTransport;
use Bitrix\Location\Routing\Transport\TransportResponse;
use Bitrix\Location\Routing\TravelProfile;
use Bitrix\Location\Routing\Waypoint;
use Bitrix\Main\Error;
use Bitrix\Main\Result;

/**
 * Parses OSRM and VROOM answers into routing DTOs. Never writes coordinates to logs.
 */
final class OsmRoutingService implements ISourceRoutingService
{
	public const LIMIT_TABLE_POINTS = 300;
	public const LIMIT_ROUTE_WAYPOINTS = 100;
	public const LIMIT_OPTIMIZE_JOBS = 100;

	private const POLYLINE_PRECISION = 6;

	public function __construct(private readonly IRoutingTransport $transport)
	{
	}

	public function getCapabilities(): Capabilities
	{
		return new Capabilities(
			TravelProfile::cases(),
			$this->transport->canOptimize(),
			[
				Capabilities::LIMIT_TABLE_POINTS => self::LIMIT_TABLE_POINTS,
				Capabilities::LIMIT_ROUTE_WAYPOINTS => self::LIMIT_ROUTE_WAYPOINTS,
				Capabilities::LIMIT_OPTIMIZE_JOBS => self::LIMIT_OPTIMIZE_JOBS,
			],
		);
	}

	public function buildMatrix(array $sources, ?array $destinations, MatrixOptions $options): MatrixResult
	{
		$result = new MatrixResult();
		$startedAt = hrtime(true);

		if ($sources === [] || $destinations === [])
		{
			$count = count($sources) + count($destinations ?? []);
			$this->fail($result, RoutingErrorCode::INVALID_INPUT, 'table', $count, $startedAt);
			return $result;
		}

		$axisSize = max(count($sources), count($destinations ?? []));
		if ($axisSize > self::LIMIT_TABLE_POINTS)
		{
			$this->fail($result, RoutingErrorCode::TOO_MANY_POINTS, 'table', $axisSize, $startedAt);
			return $result;
		}

		$points = array_values($sources);
		if ($destinations === null && count($points) === 1)
		{
			$destinations = $points;
		}

		$sourceIndexes = array_keys($points);
		$destinationIndexes = $sourceIndexes;
		if ($destinations !== null)
		{
			$sourcePositions = [];
			// A single-point snap still needs two coordinates in the OSRM URL.
			if (count($sources) > 1 || count($destinations) > 1)
			{
				foreach ($points as $index => $point)
				{
					$sourcePositions[$this->coordinateKey($point)][] = $index;
				}
			}

			$destinationIndexes = [];
			foreach ($destinations as $point)
			{
				$key = $this->coordinateKey($point);
				if (!empty($sourcePositions[$key]))
				{
					$destinationIndexes[] = array_pop($sourcePositions[$key]);
				}
				else
				{
					$destinationIndexes[] = count($points);
					$points[] = $point;
				}
			}
		}

		if (count($points) > self::LIMIT_TABLE_POINTS)
		{
			$this->fail($result, RoutingErrorCode::TOO_MANY_POINTS, 'table', count($points), $startedAt);
			return $result;
		}

		$response = $this->transport->table(
			$this->toPairs($points),
			$sourceIndexes,
			$destinationIndexes,
			$options->getDeadlineSeconds(),
			$options->getProfile(),
		);

		$code = $this->detectErrorCode($response);
		$body = $response->getBody();
		if ($code === null && !isset($body['durations'], $body['distances']))
		{
			$code = RoutingErrorCode::UPSTREAM_ERROR;
		}
		if ($code !== null)
		{
			$this->fail($result, $code, 'table', count($points), $startedAt);
			return $result;
		}

		return $result->setMatrix(new Matrix(
			$this->roundCells($body['durations']),
			$this->roundCells($body['distances']),
			$this->extractSnaps($body['sources'] ?? [], count($sourceIndexes)),
			$this->extractSnaps($body['destinations'] ?? [], count($destinationIndexes)),
		));
	}

	public function buildRoute(array $waypoints, RouteOptions $options): RouteResult
	{
		$result = new RouteResult();
		$startedAt = hrtime(true);
		$count = count($waypoints);

		if ($count < 2)
		{
			$this->fail($result, RoutingErrorCode::INVALID_INPUT, 'route', $count, $startedAt);
			return $result;
		}

		if ($count > self::LIMIT_ROUTE_WAYPOINTS)
		{
			$this->fail($result, RoutingErrorCode::TOO_MANY_POINTS, 'route', $count, $startedAt);
			return $result;
		}

		$points = array_map(
			static fn(Waypoint $waypoint): Point => $waypoint->getPoint(),
			array_values($waypoints),
		);
		$geometry = $options->isGeometryRequested();
		$response = $this->transport->route(
			$this->toPairs($points),
			$geometry,
			$options->getDeadlineSeconds(),
			$options->getProfile(),
		);

		$code = $this->detectErrorCode($response);
		$body = $response->getBody();
		$osrmRoute = $body['routes'][0] ?? null;
		if ($code === null && (!is_array($osrmRoute) || count($osrmRoute['legs'] ?? []) !== $count - 1))
		{
			$code = RoutingErrorCode::UPSTREAM_ERROR;
		}

		$polylines = null;
		if ($code === null && $geometry)
		{
			$polylines = $this->cutGeometry($osrmRoute);
			if ($polylines === null)
			{
				$code = RoutingErrorCode::UPSTREAM_ERROR;
			}
		}

		if ($code !== null)
		{
			$this->fail($result, $code, 'route', $count, $startedAt, $response->getStatus());
			return $result;
		}

		$legs = [];
		$distance = 0;
		$duration = 0;
		foreach ($osrmRoute['legs'] as $index => $osrmLeg)
		{
			$legDistance = (int)round($osrmLeg['distance'] ?? 0);
			$legDuration = (int)round($osrmLeg['duration'] ?? 0);
			$legs[] = new RouteLeg($legDistance, $legDuration, $polylines[$index] ?? null);
			$distance += $legDistance;
			$duration += $legDuration;
		}

		return $result->setRoute(new Route($distance, $duration, $legs));
	}

	public function optimize(OptimizationProblem $problem, OptimizeOptions $options): OptimizationResult
	{
		$result = new OptimizationResult();
		$startedAt = hrtime(true);
		$count = count($problem->getJobs()) + count($problem->getShipments());

		if (!$this->transport->canOptimize())
		{
			$this->fail($result, RoutingErrorCode::ROUTING_UNAVAILABLE, 'optimize', $count, $startedAt);
			return $result;
		}

		if ($count > self::LIMIT_OPTIMIZE_JOBS)
		{
			$this->fail($result, RoutingErrorCode::TOO_MANY_POINTS, 'optimize', $count, $startedAt);
			return $result;
		}

		$durations = $problem->getDurations();
		if ($durations === null || count($durations) !== count($problem->getPlaces()))
		{
			$this->fail($result, RoutingErrorCode::INVALID_INPUT, 'optimize', $count, $startedAt);
			return $result;
		}

		$deadlineSeconds = $options->getDeadlineSeconds();
		$input = $this->buildVroomInput($problem, $deadlineSeconds);
		if ($input === null)
		{
			$this->fail($result, RoutingErrorCode::INVALID_INPUT, 'optimize', $count, $startedAt);

			return $result;
		}

		$response = $this->transport->optimize($input, $deadlineSeconds);

		$code = $this->detectErrorCode($response);
		$body = $response->getBody();
		if ($code === null && (int)($body['code'] ?? 0) !== 0)
		{
			$code = (int)$body['code'] === 2 ? RoutingErrorCode::INVALID_INPUT : RoutingErrorCode::UPSTREAM_ERROR;
		}
		$plan = $code === null ? $this->parsePlan($problem, $body) : null;
		if ($code === null && $plan === null)
		{
			$code = RoutingErrorCode::UPSTREAM_ERROR;
		}
		if ($code !== null)
		{
			$this->fail($result, $code, 'optimize', $count, $startedAt);
			return $result;
		}

		return $result->setPlan($plan);
	}

	private function buildVroomInput(OptimizationProblem $problem, int $deadlineSeconds): ?array
	{
		$offset = $this->vroomTimeOffset($problem);
		$profile = null;
		$vehicles = [];
		foreach ($problem->getVehicles() as $vehicle)
		{
			$vehicleProfile = $vehicle->getProfile()->value;
			$profile ??= $vehicleProfile;
			if ($vehicleProfile !== $profile)
			{
				return null;
			}

			$item = [
				'id' => $vehicle->getId(),
				'profile' => $vehicleProfile,
			];
			if ($vehicle->getStartIndex() !== null)
			{
				$item['start_index'] = $vehicle->getStartIndex();
			}
			if ($vehicle->getEndIndex() !== null)
			{
				$item['end_index'] = $vehicle->getEndIndex();
			}
			if ($vehicle->getTimeWindow() !== null)
			{
				$item['time_window'] = $this->offsetTimeWindow($vehicle->getTimeWindow(), $offset);
			}
			$vehicles[] = $item;
		}

		$jobs = [];
		foreach ($problem->getJobs() as $job)
		{
			$jobs[] = [
				'id' => $job->getId(),
				'location_index' => $job->getPlaceIndex(),
				'service' => $job->getServiceSeconds(),
			] + $this->buildTimeWindows($job->getTimeWindows(), $offset);
		}

		$shipments = [];
		foreach ($problem->getShipments() as $shipment)
		{
			$shipments[] = [
				'pickup' => $this->buildShipmentStep($shipment->getId(), $shipment->getPickup(), $offset),
				'delivery' => $this->buildShipmentStep($shipment->getId(), $shipment->getDelivery(), $offset),
			];
		}

		$matrix = ['durations' => $problem->getDurations()];
		if ($problem->getDistances() !== null)
		{
			$matrix['distances'] = $problem->getDistances();
		}

		$input = [
			'vehicles' => $vehicles,
			'jobs' => $jobs,
			'matrices' => [($profile ?? TravelProfile::Car->value) => $matrix],
			'options' => ['l' => $deadlineSeconds],
		];
		if ($shipments !== [])
		{
			$input['shipments'] = $shipments;
		}

		return $input;
	}

	private function buildShipmentStep(int $id, ShipmentStep $step, int $offset): array
	{
		return [
			'id' => $id,
			'location_index' => $step->getPlaceIndex(),
			'service' => $step->getServiceSeconds(),
		] + $this->buildTimeWindows($step->getTimeWindows(), $offset);
	}

	/**
	 * VROOM rejects an empty time_windows list, so the key is omitted then.
	 *
	 * @param list<array{int, int}> $timeWindows
	 */
	private function buildTimeWindows(array $timeWindows, int $offset): array
	{
		if ($timeWindows === [])
		{
			return [];
		}

		return ['time_windows' => array_map(
			fn (array $window): array => $this->offsetTimeWindow($window, $offset),
			$timeWindows,
		)];
	}

	/** VROOM uses unsigned times. Move the origin for a route that starts before the date's midnight. */
	private function vroomTimeOffset(OptimizationProblem $problem): int
	{
		$first = 0;
		foreach ($problem->getVehicles() as $vehicle)
		{
			$first = min($first, ...($vehicle->getTimeWindow() ?? [0]));
		}
		foreach ($problem->getJobs() as $job)
		{
			foreach ($job->getTimeWindows() as $window)
			{
				$first = min($first, ...$window);
			}
		}
		foreach ($problem->getShipments() as $shipment)
		{
			foreach ([$shipment->getPickup(), $shipment->getDelivery()] as $step)
			{
				foreach ($step->getTimeWindows() as $window)
				{
					$first = min($first, ...$window);
				}
			}
		}

		return -$first;
	}

	/**
	 * @param array{int, int} $window
	 * @return array{int, int}
	 */
	private function offsetTimeWindow(array $window, int $offset): array
	{
		[$from, $to] = array_values($window);

		return [$from + $offset, $to + $offset];
	}

	/**
	 * @return ?OptimizationPlan null when the answer holds no plan of the vehicles asked: no list of routes, a route
	 *     without its vehicle or of a vehicle not asked, a job without its id
	 */
	private function parsePlan(OptimizationProblem $problem, array $body): ?OptimizationPlan
	{
		$unassignedItems = $body['unassigned'] ?? [];
		if (!is_array($body['routes'] ?? null) || !is_array($unassignedItems))
		{
			return null;
		}

		$routes = [];
		foreach ($problem->getVehicles() as $vehicle)
		{
			$routes[$vehicle->getId()] = [];
		}

		$steps = [];
		foreach ($body['routes'] as $route)
		{
			$vehicleId = is_array($route) ? $this->idOf($route['vehicle'] ?? null) : null;
			$routeItems = is_array($route) ? $route['steps'] ?? [] : null;
			if ($vehicleId === null || !array_key_exists($vehicleId, $routes) || !is_array($routeItems))
			{
				return null;
			}

			$jobIds = [];
			$routeSteps = [];
			foreach ($routeItems as $step)
			{
				if (!is_array($step))
				{
					return null;
				}

				$type = $step['type'] ?? null;
				if (!in_array($type, ['job', 'pickup', 'delivery'], true))
				{
					continue;
				}

				$id = $this->idOf($step['id'] ?? $step['job'] ?? null);
				if ($id === null)
				{
					return null;
				}

				$routeSteps[] = ['type' => $type, 'id' => $id];
				if ($type === 'job')
				{
					$jobIds[] = $id;
				}
			}
			$routes[$vehicleId] = $jobIds;
			$steps[$vehicleId] = $routeSteps;
		}

		$unassigned = [];
		$unassignedShipments = [];
		foreach ($unassignedItems as $item)
		{
			$id = is_array($item) ? $this->idOf($item['id'] ?? null) : null;
			if ($id === null)
			{
				return null;
			}

			if (in_array($item['type'] ?? 'job', ['pickup', 'delivery'], true))
			{
				$unassignedShipments[$id] = $id;
			}
			else
			{
				$unassigned[] = $id;
			}
		}

		return new OptimizationPlan($routes, $unassigned, $steps, array_values($unassignedShipments));
	}

	/**
	 * The ids of the vehicles and the jobs are the integers of the problem.
	 */
	private function idOf(mixed $value): ?int
	{
		return is_int($value) ? $value : null;
	}

	/**
	 * Each leg annotation describes the consecutive segments it contributes to the unsimplified overview.
	 *
	 * @return ?list<string> polylines of precision 6, one per leg; null if the answer is inconsistent
	 */
	private function cutGeometry(array $osrmRoute): ?array
	{
		if (!is_string($osrmRoute['geometry'] ?? null))
		{
			return null;
		}

		try
		{
			$vertices = PolylineCodec::decode($osrmRoute['geometry'], self::POLYLINE_PRECISION);
		}
		catch (\InvalidArgumentException)
		{
			return null;
		}

		$last = count($vertices) - 1;
		if ($last < 0)
		{
			return null;
		}

		$polylines = [];
		$start = 0;
		foreach ($osrmRoute['legs'] as $leg)
		{
			$segments = $leg['annotation']['distance'] ?? null;
			if (!is_array($segments) || $start + count($segments) > $last)
			{
				return null;
			}

			$length = count($segments);
			$slice = array_slice($vertices, $start, $length + 1);
			$polylines[] = PolylineCodec::encode($slice, self::POLYLINE_PRECISION);
			$start += $length;
		}

		return $start === $last ? $polylines : null;
	}

	private function detectErrorCode(TransportResponse $response): ?string
	{
		if ($response->getFailure() === TransportResponse::FAILURE_TIMEOUT)
		{
			return RoutingErrorCode::TIMEOUT;
		}

		if ($response->getFailure() !== null)
		{
			return RoutingErrorCode::ROUTING_UNAVAILABLE;
		}

		if ($response->getStatus() === 503)
		{
			return RoutingErrorCode::SERVICE_BUSY;
		}

		$osrmCode = $response->getBody()['code'] ?? null;
		if ($osrmCode === 'NoRoute')
		{
			return RoutingErrorCode::NO_ROUTE;
		}
		if ($osrmCode === 'NoSegment')
		{
			return RoutingErrorCode::POINT_OUT_OF_COVERAGE;
		}
		if ($osrmCode === 'TooBig')
		{
			return RoutingErrorCode::TOO_MANY_POINTS;
		}

		$status = $response->getStatus();
		if ($status >= 400 && $status < 500)
		{
			return RoutingErrorCode::INVALID_INPUT;
		}
		if ($status < 200 || $status >= 300 || $response->getBody() === null)
		{
			return RoutingErrorCode::UPSTREAM_ERROR;
		}
		if (is_string($osrmCode) && $osrmCode !== 'Ok')
		{
			return RoutingErrorCode::INVALID_INPUT;
		}

		return null;
	}

	private function coordinateKey(Point $point): string
	{
		// Compare the exact doubles, treating negative and positive zero as the same coordinate.
		return pack('dd', $point->getLat() + 0.0, $point->getLng() + 0.0);
	}

	/**
	 * @param list<Point> $points
	 * @return list<array{float, float}>
	 */
	private function toPairs(array $points): array
	{
		return array_map(
			static fn(Point $point): array => [$point->getLat(), $point->getLng()],
			array_values($points),
		);
	}

	/**
	 * @return list<list<?int>>
	 */
	private function roundCells(array $rows): array
	{
		return array_map(
			static fn(array $row): array => array_map(
				static fn($cell): ?int => is_numeric($cell) ? (int)round($cell) : null,
				array_values($row),
			),
			array_values($rows),
		);
	}

	/**
	 * @return list<?float>
	 */
	private function extractSnaps(array $waypoints, int $count): array
	{
		$snaps = [];
		for ($i = 0; $i < $count; $i++)
		{
			$distance = $waypoints[$i]['distance'] ?? null;
			$snaps[] = is_numeric($distance) ? (float)$distance : null;
		}

		return $snaps;
	}

	private function fail(
		Result $result,
		string $code,
		string $operation,
		int $pointsCount,
		int $startedAt,
		?int $upstreamStatus = null,
	): void
	{
		$data = $upstreamStatus > 0 ? ['upstreamStatus' => $upstreamStatus] : null;
		$result->addError(new Error('Routing failed: ' . $code, $code, $data));

		$callerError = $code === RoutingErrorCode::INVALID_INPUT || $code === RoutingErrorCode::TOO_MANY_POINTS;

		try
		{
			LoggerService::getInstance()->log(
				$callerError ? LoggerService\LogLevel::WARNING : LoggerService\LogLevel::ERROR,
				'Routing {operation} failed: {code}, {ms} ms, {points} points',
				0,
				[
					'operation' => $operation,
					'code' => $code,
					'ms' => (int)((hrtime(true) - $startedAt) / 1_000_000),
					'points' => $pointsCount,
				],
			);
		}
		catch (\Throwable)
		{
			// Logging must never break the caller.
		}
	}
}
