<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\QueuedOptimizationMessage;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingMode;
use Bitrix\StaffTrack\Public\Provider\Delivery\RoutingModeProvider;

class QueuedRouteOptimization
{
	public function __construct(
		private readonly OptimizationRepository $optimizations = new OptimizationRepository(),
	)
	{
	}

	/**
	 * @param array<int, string> $fingerprints routes as the distribution left them, keyed by driver
	 * @return list<array{id: int, driverId: int}>
	 */
	public function enqueue(Date $date, int $authorId, array $fingerprints): array
	{
		if ($fingerprints === [] || !(new RoutingGateway())->canOptimize())
		{
			return [];
		}

		$jobs = [];
		foreach ($fingerprints as $driverId => $fingerprint)
		{
			$id = null;
			try
			{
				$id = $this->optimizations->add($date, $driverId, $authorId, time(), $fingerprint, queued: true);
				(new QueuedOptimizationMessage($id))->send(QueuedOptimizationMessage::QUEUE);
				$jobs[] = ['id' => $id, 'driverId' => $driverId];
			}
			catch (\Throwable $exception)
			{
				Application::getInstance()->getExceptionHandler()->writeToLog($exception);
				if ($id !== null)
				{
					$this->optimizations->finishQueued($id, OptimizationRepository::STATUS_FAILED);
				}
			}
		}

		return $jobs;
	}

	/**
	 * @return bool false when another calculation holds the portal's slot and this job must retry
	 */
	public function execute(int $id): bool
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $this->executeOnPrimary($id);
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	private function executeOnPrimary(int $id): bool
	{
		if (!$this->optimizations->lockStart())
		{
			return false;
		}

		try
		{
			$job = $this->optimizations->get($id);
			if ($job === null || $job['status'] !== OptimizationRepository::STATUS_QUEUED)
			{
				return true;
			}

			$now = time();
			$today = Date::createFromTimestamp($now + \CTimeZone::GetOffset($job['authorId']));
			if ($job['date']->format('Y-m-d') < $today->format('Y-m-d'))
			{
				$this->optimizations->finishQueued($id, OptimizationRepository::STATUS_CHANGED);

				return true;
			}

			if ($this->optimizations->hasRunningAfter($now - StartRouteOptimization::BUSY_SECONDS))
			{
				return false;
			}

			if (!$this->optimizations->startQueued($id, $now))
			{
				return true;
			}
		}
		finally
		{
			$this->optimizations->unlockStart();
		}

		try
		{
			if ((new RoutingModeProvider())->mode() === RoutingMode::Roads)
			{
				(new RunRouteOptimization($job['authorId']))->execute($id, automatic: true);
			}
			else
			{
				$this->optimizations->finish($id, OptimizationRepository::STATUS_FAILED);
			}
		}
		catch (\Throwable $exception)
		{
			Application::getInstance()->getExceptionHandler()->writeToLog($exception);
			$this->optimizations->finish($id, OptimizationRepository::STATUS_FAILED);
		}

		return true;
	}
}
