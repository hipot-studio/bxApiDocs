<?php

namespace Bitrix\Location\Service;

use Bitrix\Location\Common\BaseService;
use Bitrix\Location\Entity\Source;
use Bitrix\Location\Geometry\Type\Point;
use Bitrix\Location\Infrastructure\Service\Config\Container;
use Bitrix\Location\Routing\Capabilities;
use Bitrix\Location\Routing\ISourceRoutingService;
use Bitrix\Location\Routing\MatrixOptions;
use Bitrix\Location\Routing\MatrixResult;
use Bitrix\Location\Routing\OptimizationProblem;
use Bitrix\Location\Routing\OptimizationResult;
use Bitrix\Location\Routing\OptimizeOptions;
use Bitrix\Location\Routing\RouteOptions;
use Bitrix\Location\Routing\RouteResult;
use Bitrix\Location\Routing\RoutingErrorCode;
use Bitrix\Location\Routing\Waypoint;
use Bitrix\Main\Error;

/**
 * Travel time matrices, routes and visit order optimization over the routing service of the current source.
 */
final class RoutingService extends BaseService
{
	protected static $instance;
	private ?Source $source;

	protected function __construct(Container $config)
	{
		parent::__construct($config);

		$this->source = $config->get('source');
	}

	/**
	 * Does not touch the network: checks the source and the option only.
	 */
	public function isAvailable(): bool
	{
		return $this->getSourceService() !== null;
	}

	public function getCapabilities(): Capabilities
	{
		return $this->getSourceService()?->getCapabilities() ?? new Capabilities([], false, []);
	}

	/**
	 * @param list<Point> $sources
	 * @param ?list<Point> $destinations null means the same list as $sources
	 */
	public function buildMatrix(array $sources, ?array $destinations, MatrixOptions $options): MatrixResult
	{
		$service = $this->getSourceService();
		if ($service === null)
		{
			return $this->unavailable(new MatrixResult());
		}

		return $service->buildMatrix($sources, $destinations, $options);
	}

	/**
	 * @param list<Waypoint> $waypoints
	 */
	public function buildRoute(array $waypoints, RouteOptions $options): RouteResult
	{
		$service = $this->getSourceService();
		if ($service === null)
		{
			return $this->unavailable(new RouteResult());
		}

		return $service->buildRoute($waypoints, $options);
	}

	public function optimize(OptimizationProblem $problem, OptimizeOptions $options): OptimizationResult
	{
		$service = $this->getSourceService();
		if ($service === null)
		{
			return $this->unavailable(new OptimizationResult());
		}

		return $service->optimize($problem, $options);
	}

	private function getSourceService(): ?ISourceRoutingService
	{
		return $this->source?->makeRoutingService();
	}

	/**
	 * @template T of \Bitrix\Main\Result
	 * @param T $result
	 * @return T
	 */
	private function unavailable(\Bitrix\Main\Result $result): \Bitrix\Main\Result
	{
		return $result->addError(new Error('Routing is not available', RoutingErrorCode::ROUTING_UNAVAILABLE));
	}
}
