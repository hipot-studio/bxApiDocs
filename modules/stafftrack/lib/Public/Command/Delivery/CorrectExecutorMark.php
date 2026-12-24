<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Command\Delivery;

use Bitrix\Main\DB\SqlException;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorEffectRepository;
use Bitrix\StaffTrack\Internal\Repository\Delivery\ExecutorSubmissionRepository;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorEligibility;
use Bitrix\StaffTrack\Internal\Service\Delivery\ExecutorMarkWriter;
use Bitrix\StaffTrack\Internal\Service\Delivery\PortalDeliveryCalendar;
use Bitrix\StaffTrack\Public\Provider\Delivery\ExecutorMobileAvailabilityProvider;

/** @phpstan-import-type StoredSubmission from ExecutorSubmissionRepository */
final class CorrectExecutorMark
{
	public function __construct(
		private readonly ExecutorMobileAvailabilityProvider $availability = new ExecutorMobileAvailabilityProvider(),
		private readonly ?PortalDeliveryCalendar $calendar = null,
		private readonly ExecutorMarkWriter $writer = new ExecutorMarkWriter(),
		private readonly ExecutorSubmissionRepository $submissions = new ExecutorSubmissionRepository(),
	)
	{
	}

	public function execute(
		int $actorId,
		string $requestId,
		int $visitId,
		int $expectedRevision,
		string $status,
		?string $reason = null,
		?string $reasonText = null,
	): Result
	{
		$reasonText = ExecutorResult::normalizeReasonText($reasonText);
		$hash = hash('sha256', serialize([
			$visitId, $expectedRevision, $status, $reason,
			...($reasonText === null ? [] : [$reasonText]),
		]));

		return $this->writer->onMaster(function () use (
			$actorId, $requestId, $visitId, $expectedRevision, $status, $reason, $reasonText, $hash,
		): Result {
			if ($actorId <= 0 || !ExecutorMarkWriter::isValidKey($requestId))
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::INVALID_RESULT);
			}
			$replay = $this->replay($actorId, $requestId, $hash, $status, $reason, $reasonText);
			if ($replay !== null)
			{
				return $replay;
			}
			if ($visitId <= 0 || $expectedRevision <= 0 || !ExecutorResult::isValidPair($status, $reason, $reasonText))
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::INVALID_RESULT);
			}
			if (!$this->availability->isAvailable($actorId))
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
			}
			$submission = $this->submissions->findByVisit($visitId);
			if ($submission === null || $submission['actorId'] !== $actorId)
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
			}

			return $this->correct($actorId, $requestId, $hash, $submission, $expectedRevision, $status, $reason, $reasonText);
		});
	}

	/** @param StoredSubmission $original */
	private function correct(
		int $actorId,
		string $requestId,
		string $hash,
		array $original,
		int $expectedRevision,
		string $status,
		?string $reason,
		?string $reasonText,
	): Result
	{
		$hasEvent = false;
		$effectId = null;
		try
		{
			$result = $this->writer->inTransaction(function () use (
				$actorId, $requestId, $hash, $original, $expectedRevision, $status, $reason, $reasonText, &$hasEvent, &$effectId,
			): Result {
				return $this->write(
					$actorId, $requestId, $hash, $original, $expectedRevision, $status, $reason, $reasonText, $hasEvent, $effectId,
				);
			});
		}
		catch (SqlException | PersistenceException)
		{
			try
			{
				return $this->replay($actorId, $requestId, $hash, $status, $reason, $reasonText)
					?? ExecutorMarkWriter::error(ExecutorMarkWriter::BUSY);
			}
			catch (SqlException)
			{
				return ExecutorMarkWriter::error(ExecutorMarkWriter::BUSY);
			}
		}

		if ($result->isSuccess() && $effectId !== null)
		{
			$this->writer->scheduleEffects($effectId);
		}
		$this->writer->scheduleJournal($hasEvent && $result->isSuccess());

		return $result;
	}

	/** @param StoredSubmission $original */
	private function write(
		int $actorId,
		string $requestId,
		string $hash,
		array $original,
		int $expectedRevision,
		string $status,
		?string $reason,
		?string $reasonText,
		bool &$hasEvent,
		?int &$effectId,
	): Result
	{
		$calendar = $this->calendar ?? new PortalDeliveryCalendar();
		$eligibility = new ExecutorEligibility($calendar);
		$visitId = $original['visitId'];
		$point = $this->writer->livePoint(
			$original['runId'], $original['stopId'], $visitId, $actorId, $original['planDate']->format('Y-m-d'), $eligibility,
		);
		$receipt = $this->replay($actorId, $requestId, $hash, $status, $reason, $reasonText);
		if ($receipt !== null)
		{
			return $receipt;
		}
		if ($point === null || !$eligibility->canCorrectOn($original['submittedAt']))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
		}

		$current = $this->submissions->findByVisit($visitId);
		if ($current === null || $current['actorId'] !== $actorId)
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::UNAVAILABLE);
		}
		if (!$this->submissions->updateResult($visitId, $expectedRevision, $status, $reason, $reasonText))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::REVISION_CHANGED);
		}

		$time = DateTime::createFromTimestamp($calendar->timestamp());
		$correctionId = $this->submissions->addCorrection([
			'actorId' => $actorId,
			'requestId' => $requestId,
			'requestHash' => $hash,
			'visitId' => $visitId,
			'previousStatus' => $current['executorStatus'],
			'previousReason' => $current['executorReason'],
			'previousReasonText' => $current['executorReasonText'],
			'executorRevision' => $expectedRevision + 1,
			'correctedAt' => $time,
		]);
		$hasEvent = $this->writer->writeMobile(
			$point[0], $point[1], $status, $actorId, $reasonText,
		);
		$effectId = (new ExecutorEffectRepository())->enqueue(
			ExecutorMarkWriter::EFFECT_DELIVERY_CHANGED, (string)$correctionId, $time,
		);

		return $this->present($visitId, $expectedRevision + 1, $status, $reason, $reasonText);
	}

	private function replay(
		int $actorId,
		string $requestId,
		string $hash,
		string $status,
		?string $reason,
		?string $reasonText,
	): ?Result
	{
		$correction = $this->submissions->findCorrectionByRequest($actorId, $requestId);
		if ($correction === null)
		{
			return null;
		}
		if (!hash_equals($correction['requestHash'], $hash))
		{
			return ExecutorMarkWriter::error(ExecutorMarkWriter::CONFLICT);
		}
		return $this->present($correction['visitId'], $correction['executorRevision'], $status, $reason, $reasonText);
	}

	private function present(int $visitId, int $revision, string $status, ?string $reason, ?string $reasonText): Result
	{
		return (new Result())->setData(['delivery' => [
			'visitId' => $visitId,
			'executorMark' => ['revision' => $revision, 'status' => $status, 'reason' => $reason]
				+ ($reasonText === null ? [] : ['reasonText' => $reasonText]),
		]]);
	}
}
