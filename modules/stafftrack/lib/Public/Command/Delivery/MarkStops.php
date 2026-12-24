<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\Application;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Internal\Repository\Delivery\RunRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\StopRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\DeliveryErrorCode;
use Bitrix\StaffTrack\Internal\Service\Delivery\RunChangeNotifier;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySource;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\DeliveryActivitySourceFactory;
use Bitrix\StaffTrack\Internal\Service\Delivery\Source\VisitActivitySource;

/**
 * Saves the marks of the logist on the issued stops of a set of runs: the status of the stop and of its visit, and
 * the event `marked` for the history of the deal. A visit whose activity is closed or deleted in CRM is marked too:
 * the mark of the logist does not depend on the activity; the event of a visit without an activity is not sent.
 * The stops of any date are marked, of a date that has not come as well: «not delivered» is the only way to take
 * an issued visit off its date. A cancelled visit without a mark is not marked: it is skipped; a cancelled one
 * marked before the cancel is marked again.
 *
 * @phpstan-import-type StoredStop from StopRepository
 * @phpstan-type MarkState array{
 *     id: int,
 *     deliveryStatus: string|null,
 *     deliveryReason: string|null,
 *     activityDeleted: bool,
 *     canMark: bool,
 * }
 */
class MarkStops
{
	public const REASON_MAX_LENGTH = 255;

	private const SOURCE_STATUSES = [
		StopRepository::DELIVERY_STATUS_DELIVERED => DeliveryActivitySource::STATUS_DELIVERED,
		StopRepository::DELIVERY_STATUS_NOT_DELIVERED => DeliveryActivitySource::STATUS_NOT_DELIVERED,
		'' => DeliveryActivitySource::STATUS_PLANNED,
	];

	private readonly StopRepository $stopRepository;
	private readonly RunRepository $runRepository;

	public function __construct(protected readonly int $userId)
	{
		$this->stopRepository = new StopRepository();
		$this->runRepository = new RunRepository();
	}

	/**
	 * @param array<int, string|array{status: string, reason?: string|null, expectedIssueId?: int|string}> $marks
	 *     stop id => the status, or the
	 *     status with the optional reason of "not delivered" up to {@see self::REASON_MAX_LENGTH} characters; the
	 *     reason of any other status is dropped
	 * @return Result data `runId`, `failedStopIds`, `skippedStopIds`, `stops` — list of {@see MarkState}
	 */
	public function execute(int $runId, array $marks): Result
	{
		$result = new Result();

		$byStatus = [];
		$reasons = [];
		$expectedIssues = [];
		foreach ($marks as $stopId => $mark)
		{
			if (is_array($mark) && array_key_exists('expectedIssueId', $mark))
			{
				$issueId = $mark['expectedIssueId'];
				if (!is_int($issueId) && !(is_string($issueId) && preg_match('/^\d{1,10}$/D', $issueId) === 1))
				{
					return $result->addError(new Error('The issue is not valid', DeliveryErrorCode::FIELD_INVALID));
				}

				$expectedIssues[(int)$stopId] = (int)$issueId;
			}
			$mark = $this->readMark($mark);
			if ($mark === null || (int)$stopId <= 0)
			{
				return $result->addError(new Error('The status is not valid', DeliveryErrorCode::FIELD_INVALID));
			}

			[$status, $reason] = $mark;
			$byStatus[$status][] = (int)$stopId;
			$reasons[(int)$stopId] = $reason;
		}

		if ($byStatus === [])
		{
			return $result->setData(['runId' => $runId, 'failedStopIds' => [], 'skippedStopIds' => [], 'stops' => []]);
		}

		$run = $this->runRepository->get($runId);
		if ($run === null)
		{
			return $result->addError(new Error('The runs are not found', DeliveryErrorCode::RUN_NOT_FOUND));
		}

		if (!$this->lockRuns($runId))
		{
			return $result->addError(new Error('The runs are held by another operation', DeliveryErrorCode::BUSY));
		}

		$this->useMasterOnly(true);
		try
		{
			$marked = $this->markHeld($runId, $byStatus, $reasons, $expectedIssues);
		}
		finally
		{
			$this->useMasterOnly(false);
			$this->runRepository->unlock($runId);
		}

		if (count($marked->getData()['skippedStopIds']) < count($marks))
		{
			RunChangeNotifier::getInstance()->addDates($run['date']);
		}

		return $marked;
	}

	protected function lockRuns(int $runId): bool
	{
		return $this->runRepository->lock($runId);
	}

	protected function activitySource(): DeliveryActivitySource
	{
		return DeliveryActivitySourceFactory::create();
	}

	/**
	 * @return array{string, string|null}|null the status and the reason of "not delivered"; null when the mark is not
	 *     valid
	 */
	private function readMark(mixed $mark): ?array
	{
		$reason = null;
		if (is_array($mark))
		{
			$reason = $mark['reason'] ?? null;
			$mark = $mark['status'] ?? null;
		}

		if (!is_string($mark) || !isset(self::SOURCE_STATUSES[$mark]))
		{
			return null;
		}

		if ($reason !== null && !is_string($reason))
		{
			return null;
		}

		$reason = trim((string)$reason);
		if (mb_strlen($reason) > self::REASON_MAX_LENGTH)
		{
			return null;
		}

		$isKept = $mark === StopRepository::DELIVERY_STATUS_NOT_DELIVERED && $reason !== '';

		return [$mark, $isKept ? $reason : null];
	}

	/**
	 * @param array<string, list<int>> $byStatus
	 * @param array<int, int> $expectedIssues
	 * @param array<int, string|null> $reasons stop id => reason of "not delivered"
	 */
	private function markHeld(int $runId, array $byStatus, array $reasons, array $expectedIssues): Result
	{
		$source = $this->activitySource();
		if ($source instanceof VisitActivitySource)
		{
			return $this->markWithVisitSource($source, $runId, $byStatus, $reasons, $expectedIssues);
		}

		$stops = [];
		foreach ($this->stopRepository->listByRun($runId) as $stop)
		{
			$stops[$stop['id']] = $stop;
		}

		$activityIds = [];
		foreach ($byStatus as $stopIds)
		{
			foreach ($stopIds as $stopId)
			{
				if (isset($stops[$stopId]['visitId']))
				{
					$activityIds[] = $stops[$stopId]['visitId'];
				}
			}
		}

		$activities = $activityIds === [] ? [] : $source->getByIds(array_values(array_unique($activityIds)));

		$failedIds = [];
		$skippedIds = [];
		$states = [];
		$visitMarks = [];
		$visitStopIds = [];
		foreach ($byStatus as $status => $stopIds)
		{
			$status = (string)$status;
			$savedIds = [];
			foreach ($stopIds as $stopId)
			{
				$stop = $stops[$stopId] ?? null;
				if (
					$stop === null
					|| $stop['issueId'] === null
					|| (isset($expectedIssues[$stopId]) && $stop['issueId'] !== $expectedIssues[$stopId])
				)
				{
					$skippedIds[] = $stopId;

					continue;
				}

				$activityId = $stop['visitId'];
				$activity = $activityId === null ? null : $activities[$activityId] ?? null;
				if ($activityId !== null && $activity === null)
				{
					// The visit is gone: there is nothing to mark.
					$skippedIds[] = $stopId;
					$states[] = $this->stateOf($stopId, $stop['deliveryStatus'], null, true, false);

					continue;
				}

				if ($activity !== null && $activity['isCancelled'] && $stop['deliveryStatus'] === null)
				{
					// A cancelled visit without a mark is not marked.
					$skippedIds[] = $stopId;
					$states[] = $this->stateOf($stopId, null, null, $activity['isActivityDeleted'], false);

					continue;
				}

				// Only a visit keeps the reason.
				$reason = $activityId === null ? null : $reasons[$stopId] ?? null;
				$savedIds[] = $stopId;
				$states[] = $this->stateOf(
					$stopId,
					$status === '' ? null : $status,
					$reason,
					$activity !== null && $activity['isActivityDeleted'],
					true,
				);
				if ($activityId !== null)
				{
					$visitMarks[$activityId] = ['status' => self::SOURCE_STATUSES[$status], 'reason' => $reason];
					$visitStopIds[$stopId] = $activityId;
				}
			}

			$this->stopRepository->setDeliveryStatus($savedIds, $runId, $status === '' ? null : $status);
		}

		$failedActivityIds = $visitMarks === [] ? [] : array_flip($source->mark($visitMarks, $this->userId));
		foreach ($visitStopIds as $stopId => $activityId)
		{
			if (isset($failedActivityIds[$activityId]))
			{
				$failedIds[] = $stopId;
			}
		}

		return (new Result())->setData([
			'runId' => $runId,
			'failedStopIds' => $failedIds,
			'skippedStopIds' => $skippedIds,
			'stops' => $states,
		]);
	}

	/**
	 * @param array<string, list<int>> $byStatus
	 * @param array<int, string|null> $reasons
	 * @param array<int, int> $expectedIssues
	 */
	private function markWithVisitSource(
		VisitActivitySource $source,
		int $runId,
		array $byStatus,
		array $reasons,
		array $expectedIssues,
	): Result
	{
		$marks = [];
		foreach ($byStatus as $status => $stopIds)
		{
			foreach ($stopIds as $stopId)
			{
				$marks[$stopId] = [
					'status' => self::SOURCE_STATUSES[$status],
					'reason' => $reasons[$stopId],
					'expectedIssueId' => $expectedIssues[$stopId] ?? null,
				];
			}
		}

		$result = $source->markAssignedStops($runId, $marks, $this->userId);
		$data = $result->isSuccess() ? $result->getData() : [
			'runId' => $runId,
			'failedStopIds' => array_keys($marks),
			'skippedStopIds' => [],
			'stops' => [],
		];
		unset($data['hasEvent']);

		return (new Result())->setData($data);
	}

	/**
	 * @return MarkState
	 */
	private function stateOf(int $stopId, ?string $status, ?string $reason, bool $isDeleted, bool $canMark): array
	{
		return [
			'id' => $stopId,
			'deliveryStatus' => $status,
			'deliveryReason' => $reason,
			'activityDeleted' => $isDeleted,
			'canMark' => $canMark,
		];
	}

	private function useMasterOnly(bool $state): void
	{
		Application::getInstance()->getConnectionPool()->useMasterOnly($state);
	}
}
