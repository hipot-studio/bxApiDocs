<?php

namespace Bitrix\Location\Routing;

use Bitrix\Location\Geometry\Type\Point;

interface ISourceRoutingService
{
	public function getCapabilities(): Capabilities;

	/**
	 * @param list<Point> $sources
	 * @param ?list<Point> $destinations null means the same list as $sources
	 */
	public function buildMatrix(array $sources, ?array $destinations, MatrixOptions $options): MatrixResult;

	/**
	 * @param list<Waypoint> $waypoints
	 */
	public function buildRoute(array $waypoints, RouteOptions $options): RouteResult;

	public function optimize(OptimizationProblem $problem, OptimizeOptions $options): OptimizationResult;
}
