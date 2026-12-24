<?php

namespace Bitrix\HumanResources\Contract\Repository\HcmLink;

use Bitrix\HumanResources\Item\Collection\HcmLink\JobCollection;
use Bitrix\HumanResources\Item\HcmLink\Job;
use Bitrix\HumanResources\Item;
use Bitrix\HumanResources\Type\HcmLink\JobStatus;
use Bitrix\HumanResources\Type\HcmLink\JobType;
use Bitrix\Main\Type\DateTime;

interface JobRepository
{
	public function add(Job $job): Job;

	public function update(Job $job): Job;

	public function checkIsDone(int $jobId): bool;

	public function getById(int $jobId): ?Job;

	/** Returns a fresh row locked until the caller's transaction ends. */
	public function getByIdForUpdate(int $jobId, bool $includeOutputData = true): ?Job;

	/** Returns metadata-only candidates in descending ID order. */
	public function listRecoveryCandidates(
		int $companyId,
		array $types,
		string $operationHash,
		?int $beforeId = null,
		int $pageSize = 100,
	): array;

	/** Returns pending candidates, including transport identity for legacy jobs. */
	public function listPendingRecoveryCandidates(
		int $companyId,
		array $types,
		?int $beforeId = null,
		int $pageSize = 100,
	): array;

	/** Cancels a still-expired matching legacy row under its row lock. */
	public function cancelExpiredLegacyPayrollJob(int $jobId, array $context, DateTime $cutoff): bool;

	/** Applies immutable recovery metadata to the current locked row. */
	public function updateSalaryVacationMetadata(int $jobId, array $patch): Job;

	/** Merges first-write field snapshots into the current locked row. */
	public function applySalaryVacationResult(int $jobId, array $fieldValues, ?JobStatus $status = null): Job;

	/** Cancels a status-only DONE that the caller verified has no complete payload under the row lock. */
	public function cancelIncompleteSalaryVacationJob(int $jobId, ?int $payrollErrorCode): void;

	/**
	 * @param list<int> $statusList
	 * @param DateTime $date
	 * @param int $limit
	 *
	 * @return JobCollection
	 */
	public function listByStatusListAndDate(
		array $statusList,
		?DateTime $date = null,
		int $limit = 100,
	): Item\Collection\HcmLink\JobCollection;

	/**
	 * @param JobType $type
	 * @param DateTime $date
	 * @param int $companyId
	 * @param array $statuses
	 * @param int $limit
	 *
	 * @return JobCollection
	 */
	public function getLastByTypeAndDate(JobType $type, DateTime $date, int $companyId, array $statuses, int $limit = 1): Item\Collection\HcmLink\JobCollection;

	/**
	 * @param list<int> $ids
	 * @param JobStatus $status
	 * @param DateTime|null $payrollCutoff Rechecks stale payroll rows under a lock when supplied.
	 */
	public function updateStatusByIds(array $ids, JobStatus $status, ?DateTime $payrollCutoff = null): void;

	/**
	 * @param list<int> $ids
	 *
	 * @return void
	 */
	public function increaseEventCountByIds(array $ids): void;

	/**
	 * @param DateTime $olderThanDate
	 * @param int $limit
	 *
	 * @return list<int>
	 */
	public function listIdsByDate(DateTime $olderThanDate, int $limit = 100): array;

	/**
	 * @param list<int> $ids
	 *
	 * @return void
	 */
	public function removeByIds(array $ids): void;
}
