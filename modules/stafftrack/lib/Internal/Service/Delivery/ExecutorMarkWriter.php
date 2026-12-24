<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Integration\Crm\DealReader;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorPlanRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\VisitRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Visit\VisitJournal;

/**
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-import-type StoredVisit from VisitRepository
 * @phpstan-type ManualMark array{visit: StoredVisit|null, status: string, reason: ?string}
 */
final class ExecutorMarkWriter
{
	public const EFFECT_CHECK_IN_PUBLISH = 'checkin_publish';
	public const EFFECT_CHECK_IN_CHAT = 'checkin_chat';
	public const EFFECT_CHECK_IN_DELIVERY_CHANGED = 'checkin_delivery_changed';
	// The correction selected by ID leads to the submission and to the current result of that visit.
	public const EFFECT_DELIVERY_CHANGED = 'delivery_changed';

	public const BUSY = 'APP_BUSY';
	public const CONFLICT = 'IDEMPOTENCY_CONFLICT';
	public const UNAVAILABLE = 'DELIVERY_UNAVAILABLE';
	public const ALREADY_MARKED = 'DELIVERY_ALREADY_MARKED';
	public const INVALID_RESULT = 'INVALID_DELIVERY_RESULT';
	public const REVISION_CHANGED = 'DELIVERY_REVISION_CHANGED';

	public function __construct(
		private readonly StopRepository $stops = new StopRepository(),
		private readonly VisitRepository $visits = new VisitRepository(),
		private readonly VisitJournal $journal = new VisitJournal(),
	)
	{
	}

	/** @param \Closure(): Result $operation */
	public function onMaster(\Closure $operation): Result
	{
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			return $operation();
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
	}

	/** @param \Closure(Connection): Result $operation */
	public function inTransaction(\Closure $operation): Result
	{
		$connection = Application::getConnection();
		$nested = self::hasTransaction($connection);
		$connection->startTransaction();
		try
		{
			$result = $operation($connection);
		}
		catch (\Throwable $exception)
		{
			$this->abort($connection, $nested, $exception);
			throw $exception;
		}

		if (!$result->isSuccess())
		{
			$this->abort($connection, $nested);

			return $result;
		}

		try
		{
			$connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			if (!$nested)
			{
				$this->abort($connection, false, $exception, resetServerTransaction: true);
			}

			throw $exception;
		}

		return $result;
	}

	private function abort(
		Connection $connection,
		bool $nested,
		?\Throwable $cause = null,
		bool $resetServerTransaction = false,
	): void
	{
		try
		{
			if ($resetServerTransaction && !self::hasTransaction($connection))
			{
				// Drivers decrement the depth before issuing COMMIT.
				$connection->queryExecute('ROLLBACK');

				return;
			}

			$this->rollback($connection, $nested);
		}
		catch (\Throwable $rollbackError)
		{
			// Never recover a receipt from a session whose rollback could not be confirmed.
			throw new \RuntimeException('Could not roll back the executor mark transaction', 0, $cause ?? $rollbackError);
		}
	}

	private function rollback(Connection $connection, bool $nested): void
	{
		try
		{
			$connection->rollbackTransaction();
		}
		catch (\Throwable $exception)
		{
			if (!$nested || !$exception instanceof TransactionException)
			{
				throw $exception;
			}
		}
	}

	/**
	 * @return array{StoredStop, StoredVisit}|null
	 */
	public function livePoint(
		int $runId,
		int $stopId,
		int $visitId,
		int $actorId,
		string $date,
		ExecutorEligibility $eligibility,
	): ?array
	{
		$stop = $this->stops->getForUpdate($stopId, $runId);
		if ($stop === null || $stop['visitId'] !== $visitId)
		{
			return null;
		}

		$visit = $this->visits->getForUpdate($visitId);
		if (
			$visit === null
			|| !$eligibility->isLive($stop, $visit, $actorId, $date, (new DealReader())->clientOf($visit['dealId']) !== null)
		)
		{
			return null;
		}

		return [$stop, $visit];
	}

	/** @param StoredStop $stop */
	public function canMark(array $stop, string $date, ExecutorEligibility $eligibility): bool
	{
		$issue = (new ExecutorPlanRepository())->findIssuesForStops([$stop])[$stop['id']] ?? null;

		return $issue !== null && $eligibility->canMarkOn($date, $issue['firstIssuedAt']);
	}

	/**
	 * @param StoredStop $stop
	 * @param StoredVisit $visit
	 */
	public function writeMobile(
		array $stop,
		array $visit,
		string $status,
		int $actorId,
		?string $reasonText = null,
	): bool
	{
		if ($visit['resultSource'] === VisitRepository::RESULT_SOURCE_MANUAL)
		{
			return false;
		}

		$mark = self::markOf($visit, $status, $reasonText);
		if (!$this->visits->setMobileResultIfAllowed($visit['id'], $status, $reasonText, $actorId))
		{
			return false;
		}

		$this->stops->setDeliveryStatus([$stop['id']], $stop['runId'], $status);
		if ($mark !== null)
		{
			$this->journal->recordInTransaction($visit['id'], VisitJournal::TYPE_MARKED, $mark['data'], $actorId);
		}

		return $mark !== null;
	}

	/**
	 * @param array<int, array{status: string, reason: ?string, expectedIssueId?: ?int}> $marks
	 */
	public function writeManualBatch(int $runId, array $marks, int $actorId): Result
	{
		try
		{
			$result = $this->inTransaction(
				fn (Connection $connection): Result => $this->applyManualMarks(
					$connection, $runId, $marks, $actorId,
				),
			);
		}
		catch (SqlException | PersistenceException)
		{
			return self::error(self::BUSY);
		}
		$this->scheduleJournal($result->getData()['hasEvent']);

		return $result;
	}

	/**
	 * @param array<int, array{status: string, reason: ?string, expectedIssueId?: ?int}> $marks
	 */
	private function applyManualMarks(Connection $connection, int $runId, array $marks, int $actorId): Result
	{
		$stops = $this->stops->listForUpdate($runId, array_keys($marks));
		$eligible = array_filter($stops, static function (array $stop) use ($marks): bool {
			$expectedIssueId = $marks[$stop['id']]['expectedIssueId'] ?? null;

			return $stop['issueId'] !== null && ($expectedIssueId === null || $stop['issueId'] === $expectedIssueId);
		});
		$visitIds = array_values(array_unique(array_filter(array_column($eligible, 'visitId'))));
		$visits = $this->visits->getByIdsForUpdate($visitIds);
		$submissions = (new ExecutorSubmissionRepository())->findByVisitIds($visitIds);

		$writable = [];
		$skipped = [];
		$states = [];
		foreach ($marks as $stopId => ['status' => $status, 'reason' => $reason])
		{
			if (!isset($eligible[$stopId]))
			{
				$skipped[] = $stopId;

				continue;
			}
			$stop = $eligible[$stopId];
			$visitId = $stop['visitId'];
			$visit = $visitId === null ? null : ($visits[$visitId] ?? null);
			$state = $this->manualState($stop, $visit, $status, $reason);
			$states[] = $state;
			if (!$state['canMark'])
			{
				$skipped[] = $stopId;

				continue;
			}

			$writable[$stopId] = ['visit' => $visit, 'status' => $status, 'reason' => $reason];
		}

		$failed = [];
		$hasEvent = $this->tryManualMarks($connection, $runId, $writable, $actorId, $submissions);
		if ($hasEvent === null)
		{
			$hasEvent = false;
			foreach ($writable as $stopId => $mark)
			{
				$recorded = $this->tryManualMarks($connection, $runId, [$stopId => $mark], $actorId, $submissions);
				if ($recorded === null)
				{
					$failed[] = $stopId;
				}
				$hasEvent = $hasEvent || $recorded === true;
			}
		}

		return (new Result())->setData([
			'runId' => $runId,
			'failedStopIds' => $failed,
			'skippedStopIds' => $skipped,
			'stops' => $states,
			'hasEvent' => $hasEvent,
		]);
	}

	/**
	 * @param array<int, ManualMark> $marks
	 * @param array<int, array> $submissions
	 * @return bool|null Whether an event was stored, or null if the whole batch was rolled back.
	 */
	private function tryManualMarks(
		Connection $connection,
		int $runId,
		array $marks,
		int $actorId,
		array $submissions,
	): ?bool
	{
		if ($marks === [])
		{
			return false;
		}

		$connection->queryExecute('SAVEPOINT STAFFTRACK_MANUAL_MARK');
		try
		{
			$stopsByStatus = [];
			$hasEvent = false;
			foreach ($marks as $stopId => ['visit' => $visit, 'status' => $status, 'reason' => $reason])
			{
				$stopsByStatus[$status][] = $stopId;
				if ($visit !== null)
				{
					$hasEvent = $this->writeManualResult(
						$visit, $status, $reason, $actorId, isset($submissions[$visit['id']]),
					) || $hasEvent;
				}
			}
			foreach ($stopsByStatus as $status => $stopIds)
			{
				$this->stops->setDeliveryStatus(
					$stopIds, $runId, $status === DeliveryActivitySource::STATUS_PLANNED ? null : $status,
				);
			}
		}
		catch (SqlException | PersistenceException)
		{
			$connection->queryExecute('ROLLBACK TO SAVEPOINT STAFFTRACK_MANUAL_MARK');
			$hasEvent = null;
		}
		$connection->queryExecute('RELEASE SAVEPOINT STAFFTRACK_MANUAL_MARK');

		return $hasEvent;
	}

	/**
	 * @param StoredStop $stop
	 * @param StoredVisit|null $visit
	 * @return array{id: int, deliveryStatus: ?string, deliveryReason: ?string, activityDeleted: bool, canMark: bool}
	 */
	private function manualState(array $stop, ?array $visit, string $status, ?string $reason): array
	{
		$deleted = $stop['visitId'] !== null && (
			$visit === null || $visit['state'] !== VisitRepository::STATE_ACTIVE
		);
		$activityDeleted = $deleted || ($visit !== null && ($visit['isActivityDeleted'] || $visit['activityId'] === null));
		$cancelledUnmarked = $visit !== null && $visit['cancelledBy'] !== null && $stop['deliveryStatus'] === null;
		$canMark = !$deleted && !$cancelledUnmarked;

		return [
			'id' => $stop['id'],
			'deliveryStatus' => $canMark
				? ($status === DeliveryActivitySource::STATUS_PLANNED ? null : $status)
				: $stop['deliveryStatus'],
			'deliveryReason' => $canMark && $visit !== null ? $reason : null,
			'activityDeleted' => $activityDeleted,
			'canMark' => $canMark,
		];
	}

	/**
	 * @param StoredVisit $visit
	 */
	private function writeManualResult(
		array $visit,
		string $status,
		?string $reason,
		int $actorId,
		bool $hasLinkedCheckIn,
	): bool
	{
		$mark = self::markOf($visit, $status, $reason);
		$values = $mark['values'] ?? [];
		$isReset = $status === DeliveryActivitySource::STATUS_PLANNED;
		$shouldPin = !$isReset || ($hasLinkedCheckIn && $visit['cancelledBy'] === null);
		$source = $shouldPin ? VisitRepository::RESULT_SOURCE_MANUAL : null;
		if ($mark !== null || $visit['resultSource'] !== $source)
		{
			$this->visits->updateFields($visit['id'], $values + ['resultSource' => $source], $actorId);
		}
		if ($mark !== null)
		{
			$this->journal->recordInTransaction($visit['id'], VisitJournal::TYPE_MARKED, $mark['data'], $actorId);
		}

		return $mark !== null;
	}

	/**
	 * The reason is kept only with the status "not delivered"; any other status clears it.
	 *
	 * @param StoredVisit $visit
	 * @return array{values: array{deliveryStatus: ?string, deliveryReason: ?string}, data: array}|null null when
	 *     neither the status nor the reason changes
	 */
	public static function markOf(array $visit, string $status, ?string $reason): ?array
	{
		$reason = $status === DeliveryActivitySource::STATUS_NOT_DELIVERED && $reason !== null && $reason !== '' ? $reason : null;
		if ($status === (string)$visit['deliveryStatus'] && $reason === $visit['deliveryReason'])
		{
			return null;
		}

		return [
			'values' => ['deliveryStatus' => $status === '' ? null : $status, 'deliveryReason' => $reason],
			'data' => ['status' => $status] + ($reason === null ? [] : ['reason' => $reason]),
		];
	}

	public function scheduleJournal(bool $hasEvent): void
	{
		if ($hasEvent && !self::hasTransaction(Application::getConnection()))
		{
			$this->journal->afterCommit();
		}
	}

	public function scheduleEffects(int ...$effectIds): void
	{
		if ($effectIds === [] || self::hasTransaction(Application::getConnection()))
		{
			return;
		}

		$operation = 'queue/' . implode(',', $effectIds);
		try
		{
			Application::getInstance()->addBackgroundJob(static function () use ($effectIds, $operation): void {
				try
				{
					(new ExecutorEffectWorker())->runBatch(array_values($effectIds), new \Bitrix\Main\Type\DateTime());
				}
				catch (\Throwable $exception)
				{
					ExecutorEffectLog::failure($operation, $exception::class);
				}
			});
		}
		catch (\Throwable $exception)
		{
			ExecutorEffectLog::failure($operation, 'schedule: ' . $exception::class);
		}
	}

	private static function hasTransaction(Connection $connection): bool
	{
		return method_exists($connection, 'isTransactionActive') && $connection->isTransactionActive();
	}

	public static function error(string $code): Result
	{
		return (new Result())->addError(new Error($code, $code));
	}

	public static function isValidKey(string $key): bool
	{
		return $key !== '' && strlen($key) <= 64 && preg_match('/\A[a-zA-Z0-9_-]+\z/', $key) === 1;
	}
}
