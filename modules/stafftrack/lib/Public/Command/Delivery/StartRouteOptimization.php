<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

/**
 * The press of «Оптимизировать порядок» (PRD Д-17): records the calculation with the moment of the press and the
 * stops of the driver as they are. The caller schedules the calculation ({@see RunRouteOptimization}). The page
 * asks the outcome by the id. One calculation runs on the portal at a time:
 * another press waits for it, not longer than 20 s from its press. There is no optimization by the straight line
 * (design 10.3): by roads only, with VROOM.
 */
class StartRouteOptimization
{
	public const BUSY_SECONDS = 20;

	private readonly OptimizationRepository $optimizations;

	public function __construct(protected readonly int $userId)
	{
		$this->optimizations = new OptimizationRepository();
	}

	/**
	 * @return Result data `id` — the calculation
	 */
	public function execute(Date $date, int $driverId): Result
	{
		$result = new Result();
		if ($this->routingMode() !== RoutingMode::Roads || !$this->routingGateway()->canOptimize())
		{
			return $result->addError(
				new Error('The order is calculated by roads only', DeliveryErrorCode::ROUTING_UNAVAILABLE),
			);
		}
		if ($driverId <= 0)
		{
			return $result->addError(new Error('The driver is not valid', DeliveryErrorCode::DRIVER_INVALID));
		}

		$refusal = (new PastDateRule())->refusal($date, $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		$run = (new RunRepository())->findShared($date);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$stops = new StopRepository();
		if (!$stops->hasOptimizationCandidates($run['id'], $driverId))
		{
			return $result->addError(
				new Error('The route has fewer than two stops to optimize', DeliveryErrorCode::OPTIMIZATION_NOT_FOUND),
			);
		}

		if (!$this->optimizations->lockStart())
		{
			return $result->addError($this->busy());
		}

		try
		{
			$now = $this->time();
			$pool = Application::getInstance()->getConnectionPool();
			$pool->useMasterOnly(true);
			try
			{
				if ($this->optimizations->hasRunningAfter($now - self::BUSY_SECONDS))
				{
					return $result->addError($this->busy());
				}

				$fingerprint = $stops->driverFingerprint($run['id'], $driverId);
			}
			finally
			{
				$pool->useMasterOnly(false);
			}

			$id = $this->optimizations->add(
				$date,
				$driverId,
				$this->userId,
				$now,
				$fingerprint,
			);
		}
		finally
		{
			$this->optimizations->unlockStart();
		}

		return $result->setData(['id' => $id]);
	}

	protected function routingMode(): RoutingMode
	{
		return (new RoutingModeProvider())->mode();
	}

	protected function routingGateway(): RoutingGateway
	{
		return new RoutingGateway();
	}

	/**
	 * Now, a timestamp.
	 */
	protected function time(): int
	{
		return time();
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp($this->time() + \CTimeZone::GetOffset($this->userId));
	}

	private function busy(): Error
	{
		return new Error('Another order is being calculated', DeliveryErrorCode::OPTIMIZATION_BUSY);
	}
}
