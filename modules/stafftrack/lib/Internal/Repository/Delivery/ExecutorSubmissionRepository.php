<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Repository\Delivery;

use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\ORM\Fields\Relations\Reference;
use Bitrix\Main\ORM\Query\Join;
use Bitrix\Main\Repository\Exception\PersistenceException;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorCorrectionTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\ExecutorSubmissionTable;
use Bitrix\StaffTrack\Internal\Model\Delivery\StopTable;

/**
 * @phpstan-type NewSubmission array{
 *     actorId: int, requestId: string, requestHash: string, visitId: int, runId: int, stopId: int,
 *     planDate: Date, checkInId: int, submittedAt: DateTime, executorStatus: string, executorReason: ?string,
 *     executorReasonText?: ?string,
 * }
 * @phpstan-type StoredSubmission array{
 *     actorId: int, requestId: string, requestHash: string, visitId: int, runId: int, stopId: int,
 *     planDate: Date, checkInId: int, submittedAt: DateTime, executorStatus: string, executorReason: ?string,
 *     executorRevision: int, executorReasonText: ?string,
 *     receipt: array{checkInId: int, visitId: int, status: string, markTime: DateTime},
 * }
 * @phpstan-type Correction array{
 *     actorId: int, requestId: string, requestHash: string, visitId: int, previousStatus: string,
 *     previousReason: ?string, previousReasonText?: ?string, executorRevision: int, correctedAt: DateTime,
 * }
 */
final class ExecutorSubmissionRepository
{
	/** @param NewSubmission $submission */
	public function add(array $submission): int
	{
		$result = ExecutorSubmissionTable::add([
			'ACTOR_ID' => $submission['actorId'],
			'REQUEST_ID' => $submission['requestId'],
			'REQUEST_HASH' => $submission['requestHash'],
			'VISIT_ID' => $submission['visitId'],
			'RUN_ID' => $submission['runId'],
			'STOP_ID' => $submission['stopId'],
			'PLAN_DATE' => $submission['planDate'],
			'CHECK_IN_ID' => $submission['checkInId'],
			'SUBMITTED_AT' => $submission['submittedAt'],
			'INITIAL_STATUS' => $submission['executorStatus'],
			'EXECUTOR_STATUS' => $submission['executorStatus'],
			'EXECUTOR_REASON' => $submission['executorReason'],
			'EXECUTOR_REASON_TEXT' => $submission['executorReasonText'] ?? null,
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException('Cannot store an executor submission', errors: $result->getErrors());
		}

		return (int)$result->getId();
	}

	/** @return StoredSubmission|null */
	public function findByRequest(int $actorId, string $requestId): ?array
	{
		$row = ExecutorSubmissionTable::query()
			->setSelect(['*'])
			->where('ACTOR_ID', $actorId)
			->where('REQUEST_ID', $requestId)
			->fetch()
		;

		return is_array($row) ? $this->present($row) : null;
	}

	/** @return StoredSubmission|null */
	public function findByCheckIn(int $checkInId): ?array
	{
		$row = ExecutorSubmissionTable::query()->setSelect(['*'])->where('CHECK_IN_ID', $checkInId)->fetch();

		return is_array($row) ? $this->present($row) : null;
	}

	/**
	 * @param list<int> $checkInIds
	 * @return array<int, array{visitId: int, date: string, position: ?int, status: string}>
	 */
	public function findLinksByCheckInIds(int $actorId, array $checkInIds): array
	{
		if ($checkInIds === [])
		{
			return [];
		}

		$rows = ExecutorSubmissionTable::query()
			->registerRuntimeField(new Reference(
				'ISSUED_STOP',
				StopTable::class,
				Join::on('this.STOP_ID', 'ref.ID')
					->whereColumn('this.VISIT_ID', 'ref.VISIT_ID')
					->whereColumn('this.RUN_ID', 'ref.RUN_ID')
					->whereColumn('this.PLAN_DATE', 'ref.DELIVERY_DATE'),
				['join_type' => 'LEFT'],
			))
			->setSelect(['CHECK_IN_ID', 'VISIT_ID', 'PLAN_DATE', 'EXECUTOR_STATUS', 'POSITION' => 'ISSUED_STOP.ISSUED_NUMBER'])
			->where('ACTOR_ID', $actorId)
			->whereIn('CHECK_IN_ID', $checkInIds)
			->fetchAll()
		;

		$links = [];
		foreach ($rows as $row)
		{
			$links[(int)$row['CHECK_IN_ID']] = [
				'visitId' => (int)$row['VISIT_ID'],
				'date' => $row['PLAN_DATE']->format('Y-m-d'),
				'position' => $row['POSITION'] === null ? null : (int)$row['POSITION'],
				'status' => $row['EXECUTOR_STATUS'],
			];
		}

		return $links;
	}

	public function findCorrectedVisitId(int $correctionId): ?int
	{
		$row = ExecutorCorrectionTable::getByPrimary($correctionId, ['select' => ['VISIT_ID']])->fetch();

		return is_array($row) ? (int)$row['VISIT_ID'] : null;
	}

	/** @return StoredSubmission|null */
	public function findByVisit(int $visitId): ?array
	{
		$row = ExecutorSubmissionTable::query()->setSelect(['*'])->where('VISIT_ID', $visitId)->fetch();

		return is_array($row) ? $this->present($row) : null;
	}

	/** @return array<int, StoredSubmission> by visit identifier */
	public function findByEmployeeDate(int $actorId, Date $date): array
	{
		return $this->presentAll(ExecutorSubmissionTable::query()
			->setSelect(['*'])
			->where('ACTOR_ID', $actorId)
			->where('PLAN_DATE', $date)
			->fetchAll());
	}

	/**
	 * @param list<int> $visitIds
	 * @return array<int, StoredSubmission> by visit identifier
	 */
	public function findByVisitIds(array $visitIds): array
	{
		if ($visitIds === [])
		{
			return [];
		}

		return $this->presentAll(ExecutorSubmissionTable::query()
			->setSelect(['*'])
			->whereIn('VISIT_ID', $visitIds)
			->fetchAll());
	}

	/**
	 * @param array<array<string, mixed>> $rows
	 * @return array<int, StoredSubmission>
	 */
	private function presentAll(array $rows): array
	{
		$submissions = [];
		foreach ($rows as $row)
		{
			$submission = $this->present($row);
			$submissions[$submission['visitId']] = $submission;
		}

		return $submissions;
	}

	public function updateResult(
		int $visitId,
		int $expectedRevision,
		string $status,
		?string $reason,
		?string $reasonText = null,
	): bool
	{
		$connection = ExecutorSubmissionTable::getEntity()->getConnection();
		$table = ExecutorSubmissionTable::getTableName();
		[$set] = $connection->getSqlHelper()->prepareUpdate($table, [
			'EXECUTOR_STATUS' => $status,
			'EXECUTOR_REASON' => $reason,
			'EXECUTOR_REASON_TEXT' => $reasonText,
			'EXECUTOR_REVISION' => new SqlExpression('?# + 1', 'EXECUTOR_REVISION'),
		]);

		$connection->queryExecute(
			'UPDATE ' . $table . ' SET ' . $set . ' WHERE VISIT_ID = ' . $visitId
			. ' AND EXECUTOR_REVISION = ' . $expectedRevision,
		);

		return $connection->getAffectedRowsCount() > 0;
	}

	/**
	 * The caller records the previous values in the same transaction as the successful revision change.
	 *
	 * @param Correction $correction
	 */
	public function addCorrection(array $correction): int
	{
		$result = ExecutorCorrectionTable::add([
			'ACTOR_ID' => $correction['actorId'],
			'REQUEST_ID' => $correction['requestId'],
			'REQUEST_HASH' => $correction['requestHash'],
			'VISIT_ID' => $correction['visitId'],
			'PREVIOUS_STATUS' => $correction['previousStatus'],
			'PREVIOUS_REASON' => $correction['previousReason'],
			'PREVIOUS_REASON_TEXT' => $correction['previousReasonText'] ?? null,
			'EXECUTOR_REVISION' => $correction['executorRevision'],
			'CORRECTED_AT' => $correction['correctedAt'],
		]);
		if (!$result->isSuccess())
		{
			throw new PersistenceException('Cannot store an executor correction', errors: $result->getErrors());
		}

		return (int)$result->getId();
	}

	/** @return Correction|null */
	public function findCorrectionByRequest(int $actorId, string $requestId): ?array
	{
		$row = ExecutorCorrectionTable::query()
			->setSelect(['*'])
			->where('ACTOR_ID', $actorId)
			->where('REQUEST_ID', $requestId)
			->fetch()
		;

		return is_array($row) ? [
			'actorId' => (int)$row['ACTOR_ID'],
			'requestId' => (string)$row['REQUEST_ID'],
			'requestHash' => (string)$row['REQUEST_HASH'],
			'visitId' => (int)$row['VISIT_ID'],
			'previousStatus' => (string)$row['PREVIOUS_STATUS'],
			'previousReason' => $row['PREVIOUS_REASON'],
			'previousReasonText' => $row['PREVIOUS_REASON_TEXT'],
			'executorRevision' => (int)$row['EXECUTOR_REVISION'],
			'correctedAt' => $row['CORRECTED_AT'],
		] : null;
	}

	/** @return StoredSubmission */
	private function present(array $row): array
	{
		return [
			'actorId' => (int)$row['ACTOR_ID'],
			'requestId' => (string)$row['REQUEST_ID'],
			'requestHash' => (string)$row['REQUEST_HASH'],
			'visitId' => (int)$row['VISIT_ID'],
			'runId' => (int)$row['RUN_ID'],
			'stopId' => (int)$row['STOP_ID'],
			'planDate' => $row['PLAN_DATE'],
			'checkInId' => (int)$row['CHECK_IN_ID'],
			'submittedAt' => $row['SUBMITTED_AT'],
			'executorStatus' => (string)$row['EXECUTOR_STATUS'],
			'executorReason' => $row['EXECUTOR_REASON'],
			'executorReasonText' => $row['EXECUTOR_REASON_TEXT'],
			'executorRevision' => (int)$row['EXECUTOR_REVISION'],
			'receipt' => [
				'checkInId' => (int)$row['CHECK_IN_ID'],
				'visitId' => (int)$row['VISIT_ID'],
				'status' => (string)$row['INITIAL_STATUS'],
				'markTime' => $row['SUBMITTED_AT'],
			],
		];
	}
}
