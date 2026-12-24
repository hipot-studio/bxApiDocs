<?php

namespace Bitrix\Location\Routing;

use Bitrix\Location\Geometry\Type\Point;

final class OptimizationProblem
{
	/**
	 * All vehicles must use the same profile. The supplied matrices must be built for that profile.
	 *
	 * @param list<Point> $places
	 * @param list<Vehicle> $vehicles
	 * @param list<Job> $jobs
	 * @param ?list<list<int>> $durations
	 * @param ?list<list<int>> $distances
	 * @param list<Shipment> $shipments
	 */
	public function __construct(
		private readonly array $places,
		private readonly array $vehicles,
		private readonly array $jobs,
		private readonly ?array $durations = null,
		private readonly ?array $distances = null,
		private readonly array $shipments = [],
	)
	{
	}

	/**
	 * @return list<Point>
	 */
	public function getPlaces(): array
	{
		return $this->places;
	}

	/**
	 * @return list<Vehicle>
	 */
	public function getVehicles(): array
	{
		return $this->vehicles;
	}

	/**
	 * @return list<Job>
	 */
	public function getJobs(): array
	{
		return $this->jobs;
	}

	/**
	 * @return ?list<list<int>>
	 */
	public function getDurations(): ?array
	{
		return $this->durations;
	}

	/**
	 * @return ?list<list<int>>
	 */
	public function getDistances(): ?array
	{
		return $this->distances;
	}

	/**
	 * @return list<Shipment>
	 */
	public function getShipments(): array
	{
		return $this->shipments;
	}
}
