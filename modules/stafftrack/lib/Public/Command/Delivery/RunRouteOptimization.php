<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Integration\Location\RoutingGateway;
use Bitrix\StaffTrack\Internal\Integration\Timeman\ExecutorScheduleService;
use Bitrix\StaffTrack\Internal\Repository\Delivery\DistributionSettingsRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\OptimizationRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanData;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\DayPlanInputReader;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\OptimizationSummary;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\PlanInput;
use Bitrix\StaffTrack\Internal\Service\Delivery\Routing\RouteOptimization;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\SheetNumbers;

/**
 * The background job of «Оптимизировать порядок» (PRD Д-17): asks VROOM for the order of the stops of the driver and
 * applies it when it is better (AC-17) and the stops of the driver are as they were at the press. The deadline is
 * 15 s from the press, one retry 3 s after a busy service fits into it; after it an answer is dropped. The order and
 * the outcome are written under the lock of the runs of the date, and only over a running calculation: whatever wrote
 * first, the job or a read of the outcome after the deadline, is the outcome.
 *
 * The plan is read by the stored roads only: the job does not wait for OSRM, a place without a row of the matrix has
 * no road time and keeps its number (AC-18).
 *
 * @phpstan-import-type Optimization from OptimizationRepository
 * @phpstan-import-type Prepared from RouteOptimization
 * @phpstan-import-type OptimizeRequest from RouteOptimization
 * @phpstan-import-type PlanDriver from PlanInput
 */
class RunRouteOptimization
{
	public const DEADLINE_SECONDS = 15;
	public const RETRY_AFTER_BUSY_SECONDS = 3;

	private readonly OptimizationRepository $optimizations;
	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(
		protected readonly int $userId,
		private readonly DistributionSettingsRepository $settings = new DistributionSettingsRepository(),
	)
	{
		$this->optimizations = new OptimizationRepository();
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * @return Result data `status`: the outcome the job wrote, null when the calculation already had one
	 */
	public function execute(int $id, bool $automatic = false): Result
	{
		$result = new Result();
		$optimization = $this->optimizations->get($id);
		if ($optimization === null || $optimization['status'] !== OptimizationRepository::STATUS_RUNNING)
		{
			return $result->setData(['status' => null]);
		}

		$deadline = $optimization['startedAt'] + self::DEADLINE_SECONDS;
		$date = $optimization['date'];
		$run = $this->runRepository->findShared($date);
		if ($run === null || $this->time() >= $deadline)
		{
			return $this->finish($result, $id, OptimizationRepository::STATUS_FAILED);
		}

		$runId = $run['id'];
		$driverId = $optimization['driverId'];
		if ($this->stopRepository->driverFingerprint($runId, $driverId) !== $optimization['fingerprint'])
		{
			return $this->finish($result, $id, OptimizationRepository::STATUS_CHANGED);
		}

		$settingsStamp = $this->settings->settingsStamp();
		$reader = $this->inputReader();
		$data = $this->readInput($reader, $runId, $date, $driverId);
		$input = $data->input;
		$driver = $input === null ? null : (array_column($input->drivers, null, 'driverId')[$driverId] ?? null);
		if ($input === null || ($driver['source'] ?? $input->source) !== PlanInput::SOURCE_ROADS)
		{
			return $this->finish($result, $id, OptimizationRepository::STATUS_FAILED);
		}

		$protected = $automatic
			? array_column(array_filter(
				$this->stopRepository->sortPlacesOf($runId, $driverId),
				static fn (array $place): bool => $place['sort'] !== null
					&& $place['sortSource'] !== StopRepository::SORT_SOURCE_ROUTE,
			), 'id')
			: []
		;
		$routes = $this->routeOptimization();
		$prepared = $routes->prepare($input, $driverId, $protected);
		if (is_string($prepared))
		{
			return $this->finish($result, $id, $prepared);
		}

		$visits = $this->visits($prepared['request'], $deadline);
		if ($visits === null)
		{
			return $this->finish($result, $id, OptimizationRepository::STATUS_FAILED);
		}

		['order' => $order, 'unplaced' => $unplaced] = $routes->order($input, $driverId, $prepared, $visits);
		$after = $routes->planOf($input, $prepared['driver'], $order);
		$issuedPrefix = array_slice($prepared['driver']['stops'], 0, $prepared['issuedPrefixLength']);
		$issuedIds = array_column($issuedPrefix, 'id');
		$summary = new OptimizationSummary($input->forDriver($prepared['driver'])->dayTo, $issuedIds);
		$isBetter = $summary->isBetter($prepared['before'], $after);

		return $this->settle(
			$result,
			$id,
			$runId,
			$driverId,
			$deadline,
			$isBetter ? $order : null,
			$isBetter ? $summary->of($prepared['before'], $after, $unplaced) : [],
			$settingsStamp,
			fn (): bool => $reader->baseFactsStamp() === $data->facts->stamp
				&& $this->workdayMatches($input, $prepared['driver'], $date),
			$automatic ? $prepared['prefixLength'] : null,
		);
	}

	protected function routingGateway(): RoutingGateway
	{
		return new RoutingGateway();
	}

	protected function inputReader(): DayPlanInputReader
	{
		return new DayPlanInputReader(dispatcherId: $this->userId);
	}

	protected function newExecutorSchedules(): ExecutorScheduleService
	{
		return new ExecutorScheduleService(useCachedSchedules: false);
	}

	protected function routeOptimization(): RouteOptimization
	{
		return new RouteOptimization();
	}

	/**
	 * Now, a timestamp.
	 */
	protected function time(): int
	{
		return time();
	}

	protected function pause(int $seconds): void
	{
		sleep($seconds);
	}

	protected function offset(): int
	{
		return (int)\CTimeZone::GetOffset($this->userId);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function unlockRuns(int $runId): void
	{
		$this->runRepository->unlock($runId);
	}

	private function readInput(DayPlanInputReader $reader, int $runId, Date $date, int $driverId): DayPlanData
	{
		$now = DateTime::createFromTimestamp($this->time() + $this->offset());

		return $reader->read(
			$runId,
			$date,
			true,
			0,
			DayPlanInputReader::notBefore($date, $now),
			$this->offset(),
			storedRowsOnly: true,
			driverIds: [$driverId],
		);
	}

	/** @param PlanDriver $driver */
	private function workdayMatches(PlanInput $input, array $driver, Date $date): bool
	{
		$schedule = $this->newExecutorSchedules()->forPlanner(
			$driver['driverId'],
			$date,
			$this->offset(),
			$this->userId,
			isset($driver['timeZone']) ? new \DateTimeZone($driver['timeZone']) : null,
		);
		$from = $schedule['from'] ?? $input->dayFrom;
		$to = $schedule['to'] ?? $driver['fixed']['dayTo'] ?? $input->dayTo;

		return $from === ($driver['dayFrom'] ?? $input->dayFrom) && $to === ($driver['dayTo'] ?? $input->dayTo);
	}

	/**
	 * @param OptimizeRequest $request
	 * @return list<int>|null the stops in the order of the visits; null when VROOM gave no answer in time
	 */
	private function visits(array $request, int $deadline): ?array
	{
		$gateway = $this->routingGateway();
		if (!$gateway->canOptimize())
		{
			return null;
		}

		$answer = $gateway->optimize($request, max(1, $deadline - $this->time()));
		if ($this->isBusy($answer))
		{
			$this->pause(self::RETRY_AFTER_BUSY_SECONDS);
			if ($this->time() >= $deadline)
			{
				return null;
			}

			$answer = $gateway->optimize($request, $deadline - $this->time());
		}

		return $answer->isSuccess() ? $answer->getData()['order'] : null;
	}

	private function isBusy(Result $answer): bool
	{
		foreach ($answer->getErrors() as $error)
		{
			if ($error->getCode() === RoutingGateway::FAILURE_BUSY)
			{
				return true;
			}
		}

		return false;
	}

	/**
	 * Writes the outcome under the lock of the runs: the order when it is better and the stops of the driver are as
	 * they were at the press, before the deadline.
	 *
	 * @param list<int>|null $order null — no better
	 * @param array<string, mixed> $summary
	 * @param \Closure(): bool $planFactsMatch
	 */
	private function settle(
		Result $result,
		int $id,
		int $runId,
		int $driverId,
		int $deadline,
		?array $order,
		array $summary,
		string $settingsStamp,
		\Closure $planFactsMatch,
		?int $protectedPrefixLength,
	): Result
	{
		if (!$this->lockRuns($runId))
		{
			return $this->finish($result, $id, OptimizationRepository::STATUS_FAILED);
		}

		if (!$this->settings->lock())
		{
			$this->unlockRuns($runId);

			return $this->finish($result, $id, OptimizationRepository::STATUS_FAILED);
		}

		$this->useMasterOnly(true);
		try
		{
			$optimization = $this->optimizations->get($id);
			if ($optimization === null || $optimization['status'] !== OptimizationRepository::STATUS_RUNNING)
			{
				return $result->setData(['status' => null]);
			}

			$status = match (true)
			{
				$this->time() >= $deadline => OptimizationRepository::STATUS_FAILED,
				$this->settings->settingsStamp() !== $settingsStamp => OptimizationRepository::STATUS_CHANGED,
				$this->stopRepository->driverFingerprint($runId, $driverId) !== $optimization['fingerprint']
					=> OptimizationRepository::STATUS_CHANGED,
				!$planFactsMatch() => OptimizationRepository::STATUS_CHANGED,
				$this->time() >= $deadline => OptimizationRepository::STATUS_FAILED,
				$order === null => OptimizationRepository::STATUS_NO_BETTER,
				default => OptimizationRepository::STATUS_APPLIED,
			};
			if ($status !== OptimizationRepository::STATUS_APPLIED || $order === null)
			{
				return $this->finish($result, $id, $status);
			}

			$isApplied = $this->apply($id, $runId, $driverId, $order, $summary, $protectedPrefixLength);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->settings->unlock();
			$this->unlockRuns($runId);
		}

		if (!$isApplied)
		{
			return $result->setData(['status' => null]);
		}

		RunChangeNotifier::getInstance()->addDates($optimization['date']);

		return $result->setData(['status' => OptimizationRepository::STATUS_APPLIED]);
	}

	/**
	 * The optimized order is protected as the one of the logist (Р23).
	 *
	 * @param list<int> $order
	 * @param array<string, mixed> $summary
	 */
	private function apply(
		int $id,
		int $runId,
		int $driverId,
		array $order,
		array $summary,
		?int $protectedPrefixLength,
	): bool
	{
		$prevOrder = $this->stopRepository->sortPlacesOf($runId, $driverId);

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$this->stopRepository->fillIssuedNumbers(
				$runId,
				(new SheetNumbers())->missingIssuedNumbers($this->stopRepository->listByRun($runId)),
			);
			if ($protectedPrefixLength === null)
			{
				$this->stopRepository->setOrder($runId, $driverId, $order, StopRepository::SORT_SOURCE_MANUAL);
			}
			else
			{
				$prefix = array_fill_keys(array_slice($order, 0, $protectedPrefixLength), true);
				$positions = array_intersect_key(array_column($prevOrder, 'sort', 'id'), $prefix);
				$this->stopRepository->setOrder(
					$runId,
					$driverId,
					array_slice($order, $protectedPrefixLength),
					StopRepository::SORT_SOURCE_ROUTE,
					(int)max([0, ...array_values($positions)]),
				);
			}
			$isApplied = $this->optimizations->apply(
				$id,
				$prevOrder,
				$order,
				$this->stopRepository->driverFingerprint($runId, $driverId),
				$summary,
			);
			if ($isApplied)
			{
				$connection->commitTransaction();
			}
			else
			{
				$connection->rollbackTransaction();
			}
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();
			throw $exception;
		}

		return $isApplied;
	}

	private function finish(Result $result, int $id, string $status): Result
	{
		return $result->setData(['status' => $this->optimizations->finish($id, $status) ? $status : null]);
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
