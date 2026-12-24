<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Location;

use Bitrix\Location\Geometry\Type\Point;
use Bitrix\Location\Routing\Job;
use Bitrix\Location\Routing\MatrixOptions;
use Bitrix\Location\Routing\MatrixResult;
use Bitrix\Location\Routing\OptimizationPlan;
use Bitrix\Location\Routing\OptimizationProblem;
use Bitrix\Location\Routing\OptimizationResult;
use Bitrix\Location\Routing\OptimizeOptions;
use Bitrix\Location\Routing\RouteOptions;
use Bitrix\Location\Routing\RouteResult;
use Bitrix\Location\Routing\RoutingErrorCode;
use Bitrix\Location\Routing\Shipment;
use Bitrix\Location\Routing\ShipmentStep;
use Bitrix\Location\Routing\TravelProfile;
use Bitrix\Location\Routing\Vehicle;
use Bitrix\Location\Routing\Waypoint;
use Bitrix\Location\Service\RoutingService;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\MatrixBlock;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\WithTravelMode;

/**
 * The only door to the routing of `location`: the rest of the module passes arrays and gets arrays,
 * and never meets a type of `location`. Points are `[latitude, longitude]`.
 */
class RoutingGateway
{
	use WithTravelMode;

	public const FAILURE_TIMEOUT = 'ROUTING_TIMEOUT';
	public const FAILURE_BUSY = 'ROUTING_BUSY';
	public const FAILURE_UNAVAILABLE = 'ROUTING_UNAVAILABLE';
	public const FAILURE_FAILED = 'ROUTING_FAILED';
	public const FAILURE_NO_ROUTE = 'ROUTING_NO_ROUTE';

	private const VEHICLE_ID = 1;

	/**
	 * Does not touch the network.
	 */
	public function isAvailable(): bool
	{
		try
		{
			return $this->service()?->isAvailable() === true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	public function canOptimize(): bool
	{
		try
		{
			return $this->service()?->getCapabilities()->isOptimizationSupported() === true;
		}
		catch (\Throwable)
		{
			return false;
		}
	}

	/**
	 * @param list<array{float, float}> $sources
	 * @param ?list<array{float, float}> $destinations null: the same places as the sources
	 * @return Result data: `block` is a {@see MatrixBlock}
	 */
	public function matrix(array $sources, ?array $destinations, int $deadlineSeconds): Result
	{
		return $this->guard(function () use ($sources, $destinations, $deadlineSeconds): Result {
			$response = $this->callMatrix(
				$this->points($sources),
				$destinations === null ? null : $this->points($destinations),
				$this->mode === 'car'
					? new MatrixOptions($deadlineSeconds)
					: new MatrixOptions($deadlineSeconds, TravelProfile::from($this->mode)),
			);
			if (!$response->isSuccess())
			{
				return $this->failure($response);
			}

			$matrix = $response->getMatrix();
			if ($matrix === null)
			{
				return $this->failed();
			}

			$rows = $matrix->getSourcesCount();
			$columns = $matrix->getDestinationsCount();
			$seconds = [];
			$meters = [];
			for ($i = 0; $i < $rows; $i++)
			{
				$secondsRow = [];
				$metersRow = [];
				for ($j = 0; $j < $columns; $j++)
				{
					$secondsRow[] = $matrix->getDuration($i, $j);
					$metersRow[] = $matrix->getDistance($i, $j);
				}

				$seconds[] = $secondsRow;
				$meters[] = $metersRow;
			}

			$sourceSnaps = [];
			for ($i = 0; $i < $rows; $i++)
			{
				$sourceSnaps[] = $matrix->getSourceSnapDistance($i);
			}

			$destinationSnaps = [];
			for ($j = 0; $j < $columns; $j++)
			{
				$destinationSnaps[] = $matrix->getDestinationSnapDistance($j);
			}

			return (new Result())->setData([
				'block' => new MatrixBlock($seconds, $meters, $sourceSnaps, $destinationSnaps),
			]);
		});
	}

	/**
	 * @param list<array{float, float}> $points
	 * @return Result data: `legs` is a list of `{meters, seconds, polyline}`
	 */
	public function route(array $points, int $deadlineSeconds): Result
	{
		return $this->guard(function () use ($points, $deadlineSeconds): Result {
			$waypoints = array_map(
				static fn(Point $point): Waypoint => new Waypoint($point),
				$this->points($points),
			);

			$options = $this->mode === 'car'
				? new RouteOptions(true, $deadlineSeconds)
				: new RouteOptions(true, $deadlineSeconds, TravelProfile::from($this->mode))
			;
			$response = $this->callRoute($waypoints, $options);
			if (!$response->isSuccess())
			{
				return $this->failure($response);
			}

			$route = $response->getRoute();
			if ($route === null)
			{
				return $this->failed();
			}

			$legs = [];
			foreach ($route->getLegs() as $leg)
			{
				$legs[] = [
					'meters' => $leg->getDistance(),
					'seconds' => $leg->getDuration(),
					'polyline' => $leg->getPolyline(),
				];
			}

			return (new Result())->setData(['legs' => $legs]);
		});
	}

	/**
	 * @param array{
	 *     mode?: string,
	 *     places: list<array{float, float}>,
	 *     seconds: list<list<int>>,
	 *     meters: list<list<int>>,
	 *     start: ?int,
	 *     end: ?int,
	 *     shift: array{int, int},
	 *     jobs: list<array{id: int, place: int, service: int, windows: list<array{int, int}>}>,
	 *     shipments?: list<array{
	 *         id: int,
	 *         pickup: array{place: int, service: int, windows: list<array{int, int}>},
	 *         delivery: array{place: int, service: int, windows: list<array{int, int}>}
	 *     }>
	 * } $request indexes point to `places`, the time is in seconds from midnight
	 * @return Result data: `order` is the ids of the jobs and of the deliveries in the order of visit (a pickup is
	 *     not a visit), `unassigned` the ids of the jobs and of the shipments left out
	 */
	public function optimize(array $request, int $deadlineSeconds): Result
	{
		return $this->guard(function () use ($request, $deadlineSeconds): Result {
			$jobs = [];
			foreach ($request['jobs'] as $job)
			{
				$jobs[] = new Job($job['id'], $job['place'], $job['service'], $job['windows']);
			}
			$shipments = [];
			foreach ($request['shipments'] ?? [] as $shipment)
			{
				$shipments[] = new Shipment(
					$shipment['id'],
					$this->shipmentStep($shipment['pickup']),
					$this->shipmentStep($shipment['delivery']),
				);
			}

			$vehicle = [self::VEHICLE_ID, $request['start'], $request['end'], $request['shift']];
			$mode = $request['mode'] ?? 'car';
			if ($mode !== 'car')
			{
				$vehicle[] = TravelProfile::from($mode);
			}

			$problem = new OptimizationProblem(
				$this->points($request['places']),
				[new Vehicle(...$vehicle)],
				$jobs,
				$request['seconds'],
				$request['meters'],
				$shipments,
			);

			$response = $this->callOptimize($problem, new OptimizeOptions($deadlineSeconds));
			if (!$response->isSuccess())
			{
				return $this->failure($response);
			}

			$plan = $response->getPlan();
			if ($plan === null)
			{
				return $this->failed();
			}

			return (new Result())->setData([
				'order' => $this->visits($plan),
				'unassigned' => [...$plan->getUnassignedJobIds(), ...$plan->getUnassignedShipmentIds()],
			]);
		});
	}

	protected function service(): ?RoutingService
	{
		if (!Feature::isDeliveriesRoutingFlagEnabled() || !Loader::includeModule('location'))
		{
			return null;
		}

		return RoutingService::getInstance();
	}

	/**
	 * @param list<Point> $sources
	 * @param ?list<Point> $destinations
	 */
	protected function callMatrix(array $sources, ?array $destinations, MatrixOptions $options): MatrixResult
	{
		return $this->requireService()->buildMatrix($sources, $destinations, $options);
	}

	/**
	 * @param list<Waypoint> $waypoints
	 */
	protected function callRoute(array $waypoints, RouteOptions $options): RouteResult
	{
		return $this->requireService()->buildRoute($waypoints, $options);
	}

	protected function callOptimize(OptimizationProblem $problem, OptimizeOptions $options): OptimizationResult
	{
		return $this->requireService()->optimize($problem, $options);
	}

	private function requireService(): RoutingService
	{
		return $this->service() ?? throw new \RuntimeException('The module location is not available');
	}

	/**
	 * @param array{place: int, service: int, windows: list<array{int, int}>} $step
	 */
	private function shipmentStep(array $step): ShipmentStep
	{
		return new ShipmentStep($step['place'], $step['service'], $step['windows']);
	}

	/**
	 * @return list<int>
	 */
	private function visits(OptimizationPlan $plan): array
	{
		$steps = $plan->getSteps()[self::VEHICLE_ID] ?? null;
		if ($steps === null)
		{
			return $plan->getRoutes()[self::VEHICLE_ID] ?? [];
		}

		$visits = [];
		foreach ($steps as $step)
		{
			if ($step['type'] !== 'pickup')
			{
				$visits[] = $step['id'];
			}
		}

		return $visits;
	}

	/**
	 * @param list<array{float, float}> $coordinates
	 * @return list<Point>
	 */
	private function points(array $coordinates): array
	{
		return array_map(static fn(array $pair): Point => new Point($pair[0], $pair[1]), array_values($coordinates));
	}

	/**
	 * A throw of `location` is a failure of the routing like any other: the coordinates stay out of the message.
	 *
	 * @param callable(): Result $call
	 */
	private function guard(callable $call): Result
	{
		try
		{
			return $call();
		}
		catch (\Throwable)
		{
			return $this->failed();
		}
	}

	private function failure(Result $response): Result
	{
		$errors = $response->getErrors();
		$codes = array_map(static fn(Error $error): string => (string)$error->getCode(), $errors);
		$data = ($errors[0] ?? null)?->getCustomData();
		$status = $response instanceof RouteResult && is_array($data) ? (int)($data['upstreamStatus'] ?? 0) : 0;

		$code = match (true)
		{
			in_array(RoutingErrorCode::TIMEOUT, $codes, true) => self::FAILURE_TIMEOUT,
			$status === 429 || in_array(RoutingErrorCode::SERVICE_BUSY, $codes, true) => self::FAILURE_BUSY,
			$status >= 500 || in_array(RoutingErrorCode::ROUTING_UNAVAILABLE, $codes, true) => self::FAILURE_UNAVAILABLE,
			$response instanceof RouteResult
				&& array_intersect($codes, [RoutingErrorCode::NO_ROUTE, RoutingErrorCode::POINT_OUT_OF_COVERAGE]) !== []
					=> self::FAILURE_NO_ROUTE,
			default => self::FAILURE_FAILED,
		};

		return (new Result())->addError(new Error('Routing failed', $code));
	}

	private function failed(): Result
	{
		return (new Result())->addError(new Error('Routing failed', self::FAILURE_FAILED));
	}
}
