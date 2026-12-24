<?php

namespace Bitrix\HumanResources\Repository\HcmLink;

use Bitrix\HumanResources\Contract;
use Bitrix\HumanResources\Exception\CreationFailedException;
use Bitrix\HumanResources\Exception\UpdateFailedException;
use Bitrix\HumanResources\Item;
use Bitrix\HumanResources\Item\HcmLink\Job;
use Bitrix\HumanResources\Model;
use Bitrix\HumanResources\Service\HcmLink\SalaryVacationRecoveryService;
use Bitrix\HumanResources\Model\HcmLink\JobTable;
use Bitrix\HumanResources\Type\HcmLink\JobStatus;
use Bitrix\HumanResources\Type\HcmLink\JobType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlExpression;
use Bitrix\Main\Error;
use Bitrix\Main\ORM;
use Bitrix\Main\Type\DateTime;

class JobRepository implements Contract\Repository\HcmLink\JobRepository
{
	private readonly Connection $connection;

	public function __construct(?Connection $connection = null)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	/** @throws CreationFailedException */
	public function add(Item\HcmLink\Job $job): Item\HcmLink\Job
	{
		$model = $this->fillModelFromItem($job);
		$saveResult = $model->save();
		if ($saveResult->isSuccess() === false)
		{
			throw new CreationFailedException();
		}

		$job->id = (int)$saveResult->getId();

		return $job;
	}

	/**
	 * @param Job $job
	 * @return Job
	 * @throws UpdateFailedException
	 */
	public function update(Item\HcmLink\Job $job): Item\HcmLink\Job
	{
		if (in_array($job->type, [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], true))
		{
			return $this->updateSalaryVacationJob($job);
		}

		return $this->updateLegacyJob($job);
	}

	private function updateLegacyJob(Item\HcmLink\Job $job): Item\HcmLink\Job
	{
		$model = JobTable::getById($job->id)->fetchObject();
		if (!$model)
		{
			throw (new UpdateFailedException())
				->addError(new Error("Job #{$job->id} not found"))
			;
		}

		if ($job->status !== null)
		{
			$model->setStatus($job->status->value);
		}
		if ($job->done !== null)
		{
			$model->setProgressReceived($job->done);
		}
		if ($job->total !== null)
		{
			$model->setProgressTotal($job->total);
		}
		if (!empty($job->inputData))
		{
			$model->setInputData($model->getInputData() + $job->inputData);
		}
		if ($job->settingsData)
		{
			$model->setSettingsData(
				$job->settingsData->toArray(),
			);
		}

		if ($job->status->isFinished())
		{
			$model->setFinishedAt(new DateTime());
		}
		else
		{
			$model->setUpdatedAt(new DateTime());
		}

		$saveResult = $model->save();
		if ($saveResult->isSuccess() === false)
		{
			throw (new UpdateFailedException())
				->setErrors($saveResult->getErrorCollection())
			;
		}

		return $this->getItemFromModel($model);
	}

	protected function getItemFromModel(
		Model\HcmLink\Job $model,
		bool $includeOutputData = true,
	): Item\HcmLink\Job
	{
		return new Item\HcmLink\Job(
			companyId:    $model->getCompanyId(),
			type:         JobType::tryFrom($model->getType()) ?? JobType::UNKNOWN,
			status:       JobStatus::tryFrom($model->getStatus()) ?? JobStatus::UNKNOWN,
			done:         $model->getProgressReceived(),
			total:        $model->getProgressTotal(),
			eventCount:   $model->getEventCount(),
			createdAt:    $model->getCreatedAt(),
			updatedAt:    $model->getUpdatedAt(),
			finishedAt:   $model->getFinishedAt(),
			inputData:    $model->getInputData(),
			outputData:   $includeOutputData ? $model->getOutputData() : [],
			id:           $model->hasId() ? $model->getId() : null,
			settingsData: Job\SettingsData::fromArray($model->getSettingsData() ?? []),
		);
	}

	protected function getItemCollectionFromModelCollection(
		Model\HcmLink\JobCollection $modelCollection,
	): Item\Collection\HcmLink\JobCollection
	{
		$itemCollection = new Item\Collection\HcmLink\JobCollection();

		foreach ($modelCollection->getAll() as $model)
		{
			$itemCollection->add($this->getItemFromModel($model));
		}

		return $itemCollection;
	}

	protected function fillModelFromItem(
		Item\HcmLink\Job $item,
		?Model\HcmLink\Job $model = null,
	): Model\HcmLink\Job
	{
		$model ??= JobTable::createObject(true);
		$model
			->setCompanyId($item->companyId)
			->setType($item->type->value)
			->setStatus($item->status->value)
			->setProgressReceived($item->done)
			->setProgressTotal($item->total)
			->setInputData($item->inputData)
			->setOutputData($item->outputData)
		;

		if ($item->eventCount)
		{
			$model->setEventCount($item->eventCount);
		}
		if ($item->createdAt)
		{
			$model->setCreatedAt($item->createdAt);
		}
		if ($item->updatedAt)
		{
			$model->setUpdatedAt($item->updatedAt);
		}
		if ($item->finishedAt)
		{
			$model->setFinishedAt($item->finishedAt);
		}

		if ($item->settingsData)
		{
			$model->setSettingsData($item->settingsData->toArray());
		}

		return $model;
	}

	public function getById(int $jobId): ?Item\HcmLink\Job
	{
		$model = JobTable::query()
			->where('ID', $jobId)
			->fetchObject()
		;

		return $model ? $this->getItemFromModel($model) : null;
	}

	public function checkIsDone(int $jobId): bool
	{
		$data = JobTable::query()
			->where('ID', $jobId)
			->where('STATUS', JobStatus::DONE)
			->fetch()
		;

		return $data !== false;
	}

	public function getByIdForUpdate(int $jobId, bool $includeOutputData = true): ?Job
	{
		$select = [
			'ID', 'COMPANY_ID', 'TYPE', 'STATUS', 'PROGRESS_RECEIVED', 'PROGRESS_TOTAL', 'EVENT_COUNT',
			'CREATED_AT', 'UPDATED_AT', 'FINISHED_AT', 'SETTINGS_DATA', 'INPUT_DATA',
		];
		if ($includeOutputData)
		{
			$select[] = 'OUTPUT_DATA';
		}
		$query = JobTable::query()->setSelect($select)->where('ID', $jobId);
		$pool = Application::getInstance()->getConnectionPool();
		$pool->useMasterOnly(true);
		try
		{
			// Hydrate from the locking read to avoid a stale transaction snapshot.
			$result = $this->connection->query($query->getQuery() . ' FOR UPDATE');
		}
		finally
		{
			$pool->useMasterOnly(false);
		}
		if ($query->isFetchModificationRequired())
		{
			$result->addFetchDataModifier([$query, 'fetchDataModificationCallback']);
		}
		$model = (new ORM\Query\Result($query, $result))->fetchObject();

		return $model ? $this->getItemFromModel($model, $includeOutputData) : null;
	}

	public function listRecoveryCandidates(
		int $companyId,
		array $types,
		string $operationHash,
		?int $beforeId = null,
		int $pageSize = 100,
	): array
	{
		if (empty($types) || preg_match('/^[a-f0-9]{64}$/D', $operationHash) !== 1)
		{
			return [];
		}
		$query = $this->getRecoveryQuery($companyId, $types, $beforeId, $pageSize);
		$hash = $this->connection->getSqlHelper()->forSql($operationHash);
		$query->whereExpr("%s LIKE '%%{$hash}%%'", ['SETTINGS_DATA']);

		return $query->fetchAll();
	}

	public function listPendingRecoveryCandidates(
		int $companyId,
		array $types,
		?int $beforeId = null,
		int $pageSize = 100,
	): array
	{
		if (empty($types))
		{
			return [];
		}
		$query = $this->getRecoveryQuery($companyId, $types, $beforeId, $pageSize);
		$query->whereExpr("%s NOT LIKE '%%salaryVacationRecovery%%'", ['SETTINGS_DATA']);
		$query->addSelect('OUTPUT_DATA')->whereIn(
			'STATUS',
			array_map(static fn(JobStatus $status): int => $status->value, JobStatus::getNotFinished()),
		);

		return $query->fetchAll();
	}

	private function getRecoveryQuery(
		int $companyId,
		array $types,
		?int $beforeId,
		int $pageSize,
	): \Bitrix\Main\ORM\Query\Query
	{
		$query = JobTable::query()
			->setSelect(['ID', 'COMPANY_ID', 'TYPE', 'STATUS', 'CREATED_AT', 'UPDATED_AT',
				'FINISHED_AT', 'SETTINGS_DATA'])
			->where('COMPANY_ID', $companyId)
			->whereIn('TYPE', array_map(static fn($type): int => $type instanceof JobType ? $type->value : (int)$type, $types))
			->setOrder(['ID' => 'DESC'])
			->setLimit(max(1, min(100, $pageSize)))
		;
		if ($beforeId !== null)
		{
			$query->where('ID', '<', $beforeId);
		}

		return $query;
	}

	public function cancelExpiredLegacyPayrollJob(int $jobId, array $context, DateTime $cutoff): bool
	{
		$job = $this->getByIdForUpdate($jobId);
		$metadata = $job?->settingsData?->salaryVacationRecovery;
		if ($job === null || $job->companyId !== $context['scope']['companyId']
			|| !in_array($job->type, [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], true)
			|| $job->status->isFinished()
			|| (is_array($metadata) && ($metadata['version'] ?? null) === 1)
			|| !in_array($context['mapping']['employeeCode'], (array)($job->outputData['employees'] ?? []), true)
			|| ($job->outputData['type'] ?? null) !== $context['scope']['type']
			|| !SalaryVacationRecoveryService::isLegacyPayrollExpired($job->updatedAt, $cutoff))
		{
			return false;
		}
		$result = JobTable::update($jobId, [
			'STATUS' => JobStatus::CANCELED->value,
			'FINISHED_AT' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw (new UpdateFailedException())->setErrors($result->getErrorCollection());
		}

		return true;
	}

	public function updateSalaryVacationMetadata(int $jobId, array $patch): Job
	{
		return $this->mutateSalaryVacationJob($jobId, function (Job $current) use ($patch): void {
			$current->settingsData ??= new Job\SettingsData();
			$current->settingsData->salaryVacationRecovery = $this->mergeRecoveryMetadata(
				$current->settingsData->salaryVacationRecovery ?? [],
				$patch,
			);
		});
	}

	public function applySalaryVacationResult(int $jobId, array $fieldValues, ?JobStatus $status = null): Job
	{
		return $this->mutateSalaryVacationJob($jobId, function (Job $current) use ($fieldValues, $status): void {
			$current->inputData = $this->mergeSalaryVacationInput($current, ['fieldValues' => $fieldValues]);
			if ($status !== null && !$current->status->isFinished())
			{
				$current->status = $status;
			}
		});
	}

	public function cancelIncompleteSalaryVacationJob(int $jobId, ?int $payrollErrorCode): void
	{
		$this->mutateSalaryVacationJob($jobId, static function (Job $current) use ($payrollErrorCode): void {
			if ($current->status !== JobStatus::DONE || ($current->settingsData?->salaryVacationRecovery['version'] ?? null) !== 1)
			{
				throw new UpdateFailedException();
			}
			$current->status = JobStatus::CANCELED;
			$current->finishedAt = new DateTime();
			if ($current->type === JobType::SALARY_VACATION_REQUEST && $payrollErrorCode !== null)
			{
				$current->inputData['payrollErrorCode'] = $payrollErrorCode;
			}
		});
	}

	private function updateSalaryVacationJob(Job $incoming): Job
	{
		return $this->mutateSalaryVacationJob((int)$incoming->id, function (Job $current) use ($incoming): void {
			$current->outputData = $incoming->outputData;
			if (!$current->status->isFinished())
			{
				$current->status = $incoming->status;
			}
			$current->done = max($current->done, $incoming->done);
			$current->total = max($current->total, $incoming->total);
			$current->inputData = $this->mergeSalaryVacationInput($current, $incoming->inputData);
			$settings = $current->settingsData?->toArray() ?? [];
			$incomingSettings = $incoming->settingsData?->toArray() ?? [];
			$merged = $settings + $incomingSettings;
			if (isset($incomingSettings['salaryVacationRecovery']))
			{
				$merged['salaryVacationRecovery'] = $this->mergeRecoveryMetadata(
					$settings['salaryVacationRecovery'] ?? [],
					$incomingSettings['salaryVacationRecovery'],
				);
			}
			// Only an unassigned PIN slot can be initialized after its insert.
			foreach ($incomingSettings['documentIdByEmployeeId'] ?? [] as $employeeId => $slot)
			{
				if (!isset($settings['documentIdByEmployeeId'][$employeeId])
					|| ($current->type === JobType::PIN_REQUEST && $settings['documentIdByEmployeeId'][$employeeId] === 0))
				{
					$merged['documentIdByEmployeeId'][$employeeId] = $slot;
				}
			}
			$current->settingsData = Job\SettingsData::fromArray($merged);
		});
	}

	private function mutateSalaryVacationJob(int $jobId, callable $mutate): Job
	{
		$this->connection->startTransaction();
		try
		{
			$current = $this->getByIdForUpdate($jobId, false);
			if ($current === null || !in_array($current->type, [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], true))
			{
				throw new UpdateFailedException();
			}
			$mutate($current);
			$fields = [
				'STATUS' => $current->status->value,
				'PROGRESS_RECEIVED' => $current->done,
				'PROGRESS_TOTAL' => $current->total,
				'INPUT_DATA' => $current->inputData,
				'SETTINGS_DATA' => $current->settingsData?->toArray() ?? [],
			];
			if ($current->status->isFinished())
			{
				$current->finishedAt ??= new DateTime();
				$fields['FINISHED_AT'] = $current->finishedAt;
			}
			else
			{
				$current->updatedAt = new DateTime();
				$fields['UPDATED_AT'] = $current->updatedAt;
			}
			$result = JobTable::update($jobId, $fields);
			if (!$result->isSuccess())
			{
				throw (new UpdateFailedException())->setErrors($result->getErrorCollection());
			}
			$this->connection->commitTransaction();

			return $current;
		}
		catch (\Throwable $exception)
		{
			$this->connection->rollbackTransaction();

			throw $exception;
		}
	}

	private function mergeRecoveryMetadata(array $current, array $patch): array
	{
		$allowed = ['version', 'operationHash', 'ownerUserId', 'mapping', 'scope', 'fields',
			'pinJobId', 'documentJobId', 'pinReservedAt', 'attemptBarrierId', 'pinNotificationAttemptedAt', 'supersededAt'];
		foreach ($allowed as $key)
		{
			if ((!array_key_exists($key, $current) || $current[$key] === null) && array_key_exists($key, $patch))
			{
				$current[$key] = $patch[$key];
			}
		}

		return $current;
	}

	private function mergeSalaryVacationInput(Job $current, array $incoming): array
	{
		if (
			$current->status === JobStatus::EXPIRED
			&& $current->type === JobType::SALARY_VACATION_REQUEST
			&& in_array(0, $current->settingsData?->documentIdByEmployeeId ?? [], true)
		)
		{
			unset($incoming['fieldValues']);
		}

		$result = $current->inputData + $incoming;
		foreach ($incoming['fieldValues'] ?? [] as $employeeId => $values)
		{
			foreach ($values as $fieldId => $value)
			{
				$result['fieldValues'][$employeeId][$fieldId] ??= $value;
			}
		}

		return $result;
	}

	public function listIdsByDate(DateTime $olderThanDate, int $limit = 100): array
	{
		$modelCollection = JobTable::query()
			->setSelect(['ID'])
			->where('CREATED_AT', '<', $olderThanDate)
			->setLimit($limit)
			->fetchCollection()
		;

		$ids = [];
		foreach ($modelCollection->getAll() as $model)
		{
			$ids[] = $model->getId();
		}

		return $ids;
	}

	public function listByStatusListAndDate(array $statusList, ?DateTime $date = null, int $limit = 100): Item\Collection\HcmLink\JobCollection
	{
		if (empty($statusList))
		{
			return new Item\Collection\HcmLink\JobCollection();
		}

		$query = JobTable::query()
			->setSelect(['*'])
			->whereIn('STATUS', $statusList)
		;

		if ($date)
		{
			$query->where('UPDATED_AT', '<', $date);
		}

		if ($limit)
		{
			$query->setLimit($limit);
		}

		$modelCollection = $query->fetchCollection();

		return $this->getItemCollectionFromModelCollection($modelCollection);
	}

	public function getLastByTypeAndDate(JobType $type, ?DateTime $date, int $companyId, array $statuses, int $limit = 1): Item\Collection\HcmLink\JobCollection
	{
		$query = JobTable::query()
			->setSelect(['*'])
			->where('TYPE', $type->value)
		;

		if (isset($date))
		{
			$query->where('CREATED_AT', '>', $date);
		}

		$query->where('COMPANY_ID', $companyId)
			->whereIn('STATUS', $statuses)
			->addOrder('CREATED_AT', 'DESC')
			->setLimit($limit)
		;

		$modelCollection = $query->fetchCollection();

		return $this->getItemCollectionFromModelCollection($modelCollection);
	}

	public function updateStatusByIds(array $ids, JobStatus $status, ?DateTime $payrollCutoff = null): void
	{
		if (empty($ids))
		{
			return;
		}

		if ($payrollCutoff !== null)
		{
			foreach ($ids as $id)
			{
				$this->updateStalePayrollStatus($id, $status, $payrollCutoff);
			}

			return;
		}

		$result = JobTable::updateMulti($ids, ['STATUS' => $status->value]);
		if (!$result->isSuccess())
		{
			throw (new UpdateFailedException())->setErrors($result->getErrorCollection());
		}
	}

	private function updateStalePayrollStatus(int $id, JobStatus $status, DateTime $cutoff): void
	{
		$this->connection->startTransaction();
		try
		{
			$job = $this->getByIdForUpdate($id, false);
			if ($job !== null && !$job->status->isFinished()
				&& in_array($job->type, [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], true)
				&& SalaryVacationRecoveryService::isLegacyPayrollExpired($job->updatedAt, $cutoff))
			{
				$result = JobTable::update($id, ['STATUS' => $status->value]);
				if (!$result->isSuccess())
				{
					throw (new UpdateFailedException())->setErrors($result->getErrorCollection());
				}
			}
			$this->connection->commitTransaction();
		}
		catch (\Throwable $exception)
		{
			$this->connection->rollbackTransaction();

			throw $exception;
		}
	}

	public function increaseEventCountByIds(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		$result = JobTable::updateMulti($ids, [
			'EVENT_COUNT' => new SqlExpression('?# + 1', 'EVENT_COUNT'),
			'UPDATED_AT' => new DateTime(),
		]);
		if (!$result->isSuccess())
		{
			throw (new UpdateFailedException())->setErrors($result->getErrorCollection());
		}
	}

	public function removeByIds(array $ids): void
	{
		if (empty($ids))
		{
			return;
		}

		JobTable::deleteByFilter(['@ID' => $ids]);
	}
}
