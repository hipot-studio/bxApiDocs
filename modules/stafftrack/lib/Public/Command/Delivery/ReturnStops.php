<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\Date;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\PastDateRule;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\IssuedStopReturn;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\UnissuedStopRelease;

/**
 * «Return to the plan» of the stops the manager saw with their drivers: the issued ones that are not marked leave
 * the sheet ({@see IssuedStopReturn}), the unissued ones are taken off their drivers ({@see UnissuedStopRelease}).
 * Every stop is checked against what the manager saw under the lock of the runs, and one changed stop refuses the
 * whole return.
 */
class ReturnStops
{
	private readonly RunRepository $runRepository;
	private readonly StopRepository $stopRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->runRepository = new RunRepository();
		$this->stopRepository = new StopRepository();
	}

	/**
	 * @param array<int, ?int>|null $expectedIssues the observed issue by stop; null for legacy PHP callers
	 * @param array<int, int> $expectedDrivers the driver the manager saw by identifier of the stop
	 * @return Result data `runId`, `returnedStopIds` — the issued stops that went to the plan, `unassignedStopIds` —
	 *     the unissued stops taken off their drivers; errors {@see DeliveryErrorCode::FIELD_INVALID} with
	 *     `customData.field` `stops`, {@see DeliveryErrorCode::RUN_NOT_FOUND}, {@see DeliveryErrorCode::DATE_PAST},
	 *     {@see DeliveryErrorCode::BUSY}, {@see DeliveryErrorCode::STOP_CHANGED} with `customData.stopId`
	 */
	public function execute(int $runId, array $expectedDrivers, ?array $expectedIssues = null): Result
	{
		$result = new Result();

		if (!$this->isValid($expectedDrivers, $expectedIssues))
		{
			return $result->addError(
				new Error('The stops are not valid', DeliveryErrorCode::FIELD_INVALID, ['field' => 'stops']),
			);
		}

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		$refusal = (new PastDateRule())->refusal($run['date'], $this->today());
		if ($refusal !== null)
		{
			return $result->addError($refusal);
		}

		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$outcome = $this->returnHeld($runId, $run['date']->format('Y-m-d'), $expectedDrivers, $expectedIssues);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if (is_int($outcome))
		{
			return $result->addError(new Error(
				'The stops are changed by another operation',
				DeliveryErrorCode::STOP_CHANGED,
				['stopId' => $outcome],
			));
		}

		if ($outcome['changed'])
		{
			RunChangeNotifier::getInstance()->addDates($run['date']);
		}

		return $result->setData([
			'runId' => $runId,
			'returnedStopIds' => $outcome['returnedStopIds'],
			'unassignedStopIds' => $outcome['unassignedStopIds'],
		]);
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function today(): Date
	{
		return Date::createFromTimestamp(time() + \CTimeZone::GetOffset($this->userId));
	}

	protected function issuedStopReturn(): IssuedStopReturn
	{
		return new IssuedStopReturn(stops: $this->stopRepository);
	}

	protected function unissuedStopRelease(): UnissuedStopRelease
	{
		return new UnissuedStopRelease(stops: $this->stopRepository);
	}

	/**
	 * @param array<int, ?int>|null $expectedIssues the observed issue by stop; null for legacy PHP callers
	 * @param array<int, int> $expectedDrivers
	 */
	private function isValid(array $expectedDrivers, ?array $expectedIssues): bool
	{
		if ($expectedDrivers === [])
		{
			return false;
		}

		if ($expectedIssues !== null)
		{
			if (array_diff_key($expectedDrivers, $expectedIssues) || array_diff_key($expectedIssues, $expectedDrivers))
			{
				return false;
			}

			foreach ($expectedIssues as $issueId)
			{
				if ($issueId !== null && (!is_int($issueId) || $issueId <= 0))
				{
					return false;
				}
			}
		}

		foreach ($expectedDrivers as $stopId => $driverId)
		{
			if ($stopId <= 0 || !is_int($driverId) || $driverId <= 0)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, ?int>|null $expectedIssues the observed issue by stop; null for legacy PHP callers
	 * @param array<int, int> $expectedDrivers
	 * @return int|array{returnedStopIds: list<int>, unassignedStopIds: list<int>, changed: bool} the stop that
	 *     differs from what the manager saw, or the outcome of the return
	 */
	private function returnHeld(int $runId, string $date, array $expectedDrivers, ?array $expectedIssues): int|array
	{
		$current = $this->stopRepository->returnStopsByIds($runId, array_keys($expectedDrivers));
		$issued = [];
		$unissuedByDriver = [];
		foreach ($expectedDrivers as $stopId => $driverId)
		{
			$stop = $current[$stopId] ?? null;
			if (
				$stop === null
				|| $stop['driverId'] !== $driverId
				|| $stop['deliveryStatus'] !== null
				|| ($expectedIssues !== null && $stop['issueId'] !== $expectedIssues[$stopId])
			)
			{
				return $stopId;
			}

			if ($stop['issueId'] !== null)
			{
				$issued[] = $stop;
			}
			else
			{
				$unissuedByDriver[$driverId][] = $stop;
			}
		}

		/** @var Connection $connection */
		$connection = Application::getConnection();
		$connection->startTransaction();
		try
		{
			$returned = $this->issuedStopReturn()->returnWithOutcome($runId, $date, $issued, $this->userId);

			$unassigned = 0;
			$unassignedStopIds = [];
			$release = $this->unissuedStopRelease();
			foreach ($unissuedByDriver as $driverId => $stops)
			{
				$unassigned += $release->release($runId, $driverId, $stops, $this->userId);
				array_push($unassignedStopIds, ...array_column($stops, 'id'));
			}

			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$connection->rollbackTransaction();

			throw $exception;
		}

		return [
			'returnedStopIds' => $returned['returnedStopIds'],
			'unassignedStopIds' => $unassignedStopIds,
			'changed' => $returned['changed'] || $unassigned > 0,
		];
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
