<?php

namespace Bitrix\HumanResources\Service\HcmLink;

use Bitrix\HumanResources\Item\HcmLink\Employee;
use Bitrix\HumanResources\Item\HcmLink\Field;
use Bitrix\HumanResources\Item\HcmLink\FieldValue;
use Bitrix\HumanResources\Item\HcmLink\Job;
use Bitrix\HumanResources\Item\HcmLink\Job\SettingsData;
use Bitrix\HumanResources\Item\HcmLink\Person;
use Bitrix\HumanResources\Result\Service\HcmLink\GetFieldValueResult;
use Bitrix\HumanResources\Result\Service\HcmLink\JobServiceResult;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\HcmLink\JobStatus;
use Bitrix\HumanResources\Type\HcmLink\JobType;
use Bitrix\HumanResources\Type\HcmLink\PayrollType;
use Bitrix\Main\Data\Storage\Exception\StorageException;
use Bitrix\Main\Data\Storage\PersistentStorageInterface;
use Bitrix\Main\Data\Storage\StorageInterface;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\TransactionException;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/**
 * Direct API for requesting salary and vacation data from 1C through the asynchronous
 * HCM Link job mechanism.
 *
 * Supported flows:
 *  - getCompanies() returns companies, their fields, and mapped employees;
 *  - requestPin() asks 1C to issue a PIN through a PIN_REQUEST job;
 *  - request() sends the payroll type, optional period, and PIN to 1C;
 *  - getResult() returns the job status and received field values.
 *
 * REST event payloads contain jobId followed by outputData. company carries the portal CRM company
 * ID, while companyUid carries the 1C organization UID.
 */
class SalaryVacationApiService
{
	/** Rate limit for creating a new payroll request; recovery does not use this interval. */
	private const PIN_THROTTLE_SECONDS = 60;

	private readonly StorageInterface $storage;
	private readonly Connection $connection;

	public function __construct(?StorageInterface $storage = null, ?Connection $connection = null)
	{
		$this->storage = $storage ?? ServiceLocator::getInstance()->get(PersistentStorageInterface::class);
		$this->connection = $connection ?? Application::getConnection();
	}

	/**
	 * Returns selectable companies with their fields and employees mapped to the user.
	 *
	 * @return array{companies: list<array>}
	 */
	public function getCompanies(int $userId): array
	{
		$companyRepository = Container::getHcmLinkCompanyRepository();
		$fieldRepository = Container::getHcmLinkFieldRepository();
		$personRepository = Container::getHcmLinkPersonRepository();
		$employeeRepository = Container::getHcmLinkEmployeeRepository();

		/** @var array<int, Person> $personByCompanyId */
		$personByCompanyId = $personRepository->getByUserIdsAndGroupByCompanyId($userId);

		$companies = [];
		foreach ($companyRepository->getList() as $company)
		{
			$fields = [];
			/** @var Field $field */
			foreach ($fieldRepository->getByCompany($company->id) as $field)
			{
				$fields[] = [
					'id' => $field->id,
					'code' => $field->field,
					'title' => $field->title,
					'type' => $field->type->name,
					'entityType' => $field->entityType->name,
				];
			}

			$employees = [];
			$person = $personByCompanyId[$company->id] ?? null;
			if ($person !== null && $person->id !== null)
			{
				/** @var Employee $employee */
				foreach ($employeeRepository->getByPersonId($person->id) as $employee)
				{
					$employees[] = [
						'id' => $employee->id,
						'code' => $employee->code,
					];
				}
			}

			$companies[] = [
				'company' => [
					'id' => $company->id,
					'code' => $company->code,
					'title' => $company->title,
				],
				'fields' => $fields,
				'mappedEmployees' => $employees,
			];
		}

		return [
			'companies' => $companies,
		];
	}

	/**
	 * Returns only companies that contain an employee mapped to the user.
	 *
	 * @return array{companies: list<array{companyId: int, title: string, employees: list<array{id: int, code: string}>}>}
	 */
	public function getOwnedCompanies(int $userId): array
	{
		$personByCompanyId = Container::getHcmLinkPersonRepository()->getByUserIdsAndGroupByCompanyId($userId);
		if (empty($personByCompanyId))
		{
			return ['companies' => []];
		}

		$personIds = [];
		foreach ($personByCompanyId as $person)
		{
			if ($person->id !== null)
			{
				$personIds[] = $person->id;
			}
		}

		$employeesByPersonId = [];
		foreach (Container::getHcmLinkEmployeeRepository()->getByPersonIds($personIds) as $employee)
		{
			$employeesByPersonId[$employee->personId][] = $employee;
		}

		$companyById = [];
		foreach (
			Container::getHcmLinkCompanyRepository()->getListByIds(array_keys($personByCompanyId))
			as $company
		)
		{
			$companyById[$company->id] = $company;
		}

		$companies = [];
		foreach ($personByCompanyId as $companyId => $person)
		{
			$company = $companyById[$companyId] ?? null;
			$employees = $person->id !== null ? ($employeesByPersonId[$person->id] ?? []) : [];
			if ($company === null || empty($employees))
			{
				continue;
			}

			$companies[] = [
				'companyId' => $company->id,
				'title' => $company->title,
				'employees' => array_map(
					static fn(Employee $employee): array => [
						'id' => $employee->id,
						'code' => $employee->code,
					],
					array_values($employees),
				),
			];
		}

		return ['companies' => $companies];
	}

	/**
	 * Checks that the employee is mapped to the user's person in the company.
	 */
	public function isOwnEmployee(int $userId, int $companyId, int $employeeId): bool
	{
		return $this->getOwnEmployee($userId, $companyId, $employeeId) !== null;
	}

	public function getOwnEmployee(int $userId, int $companyId, int $employeeId): ?Employee
	{
		$personByCompanyId = Container::getHcmLinkPersonRepository()->getByUserIdsAndGroupByCompanyId($userId);

		$person = $personByCompanyId[$companyId] ?? null;
		if ($person === null || $person->id === null)
		{
			return null;
		}

		foreach (Container::getHcmLinkEmployeeRepository()->getByPersonId($person->id) as $employee)
		{
			if ($employee->id === $employeeId)
			{
				return $employee;
			}
		}

		return null;
	}

	/** Recovers a server-owned operation without sending an external request. */
	public function recover(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		?int $month = null,
		?int $year = null,
	): Result|array
	{
		return $this->recovery()->recover($userId, $companyId, $employeeId, $type, $month, $year);
	}

	/** Requests or resumes the same unused PIN generation. */
	public function requestPin(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		?int $month = null,
		?int $year = null,
		bool $repeatNotification = false,
		?int $observedJobId = null,
	): Result|JobServiceResult
	{
		return $this->requestOperation(
			$userId, $companyId, $employeeId, $type, null, $month, $year, $repeatNotification, $observedJobId,
		);
	}

	/** Reserves a PIN and persists its document before dispatching a single external event. */
	public function request(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		string $pin,
		?int $month = null,
		?int $year = null,
	): Result|JobServiceResult
	{
		if ($pin === '')
		{
			return (new Result())->addError(new Error('PIN is required', 'PIN_NOT_REUSABLE'));
		}

		return $this->requestOperation($userId, $companyId, $employeeId, $type, $pin, $month, $year);
	}

	private function requestOperation(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		?string $pin,
		?int $month,
		?int $year,
		bool $repeatNotification = false,
		?int $observedJobId = null,
	): Result|JobServiceResult
	{
		$recovery = $this->recovery();
		if ($observedJobId !== null && ($observedJobId <= 0 || $repeatNotification))
		{
			return $recovery->retryError();
		}
		$context = $recovery->resolveContext($userId, $companyId, $employeeId, $type, $month, $year, $pin === null);
		if ($context instanceof Result)
		{
			return $context;
		}
		$lock = 'hr.payroll.' . $context['operationHash'];
		if (!$this->connection->lock($lock, 1))
		{
			return $recovery->retryError();
		}
		$transactionStarted = false;
		try
		{
			$this->connection->startTransaction();
			$transactionStarted = true;
			$context = $recovery->resolveContext($userId, $companyId, $employeeId, $type, $month, $year, $pin === null);
			if ($context instanceof Result)
			{
				$this->connection->rollbackTransaction();
				$transactionStarted = false;

				return $context;
			}
			$legacyCutoff = null;
			if (!$repeatNotification)
			{
				$legacyCutoff = $recovery->cancelExpiredLegacyPayrollJobs($context);
			}
			$state = $recovery->recoverContext(
				$context,
				$legacyCutoff,
				lockPinValue: $pin === null && !$repeatNotification,
				requireExclusive: $observedJobId !== null,
			);
			if ($repeatNotification)
			{
				if (!in_array($state['state'], ['PIN_PENDING', 'PIN_READY'], true))
				{
					$this->connection->rollbackTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
				$repository = Container::getHcmLinkJobRepository();
				$pinJob = $repository->getByIdForUpdate($state['taskId'], false);
				$fresh = $recovery->stateByJob($pinJob, $context);
				if ($fresh['state'] === 'PIN_PENDING')
				{
					$this->connection->commitTransaction();
					$transactionStarted = false;

					return new JobServiceResult($pinJob);
				}
				if ($fresh['state'] !== 'PIN_READY' || (string)$fresh['pin'] === '')
				{
					$this->connection->rollbackTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
				$employee = $this->getOwnEmployee($userId, $companyId, $employeeId);
				if ($employee === null || $employee->code !== $context['mapping']['employeeCode']
					|| $employee->personId !== $context['mapping']['personId'])
				{
					$this->connection->rollbackTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
				$key = $this->buildRequestThrottleKey('pin_notification', $userId, $companyId, $employeeId, $type);
				if (!$this->acquireProtectedRequestSlot($key, self::PIN_THROTTLE_SECONDS))
				{
					$this->connection->rollbackTransaction();
					$transactionStarted = false;

					return (new Result())->addError(new Error('Too many payroll requests', 'TOO_MANY_REQUESTS'));
				}
				if (($pinJob->settingsData->salaryVacationRecovery['pinNotificationAttemptedAt'] ?? null) === null)
				{
					$repository->updateSalaryVacationMetadata($pinJob->id, ['pinNotificationAttemptedAt' => time()]);
				}
				$this->connection->commitTransaction();
				$transactionStarted = false;
				try
				{
					$sent = Container::getHcmLinkSalaryVacationPinNotificationService()->deliverValidated(
						$employee, $userId, (string)$fresh['pin'], $pinJob->id,
					);
				}
				catch (\Throwable)
				{
					$sent = false;
				}

				return $sent ? new JobServiceResult($pinJob)
					: (new Result())->addError(new Error('PIN notification failed', 'PIN_NOTIFICATION_FAILED'));
			}

			$supersededJob = null;
			if ($observedJobId !== null && $state['state'] !== 'OPERATION_BUSY')
			{
				if ($state['taskId'] !== $observedJobId)
				{
					$this->connection->commitTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
				$observedJob = Container::getHcmLinkJobRepository()->getByIdForUpdate($observedJobId, false);
				$state = $recovery->stateByJob($observedJob, $context, lockPinValue: true);
				if (in_array($state['state'], ['PIN_PENDING', 'REPORT_PENDING'], true) && $state['longWait']
					&& ($observedJob->type !== JobType::PIN_REQUEST || (string)($recovery->getPinValue(
						$observedJob, $context, true,
					)?->value ?? '') === ''))
				{
					$supersededJob = $observedJob;
				}
				if ($state['state'] === 'NONE' || ($state['reason'] ?? null) === 'consumed')
				{
					$this->connection->commitTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
			}

			$existing = $supersededJob === null ? $this->existingOperationResult($state, $pin === null, $recovery) : null;
			if ($existing !== null)
			{
				$this->connection->commitTransaction();
				$transactionStarted = false;

				return $existing;
			}
			if (empty($context['documentFields']) || $context['pinFieldId'] === null)
			{
				$this->connection->rollbackTransaction();
				$transactionStarted = false;

				return (new Result())->addError(new Error('Payroll fields are not configured', 'PAYROLL_FIELDS_NOT_CONFIGURED'));
			}

			$pinJob = null;
			$barrierPinJob = null;
			if ($pin !== null && in_array($state['state'], ['PIN_PENDING', 'PIN_READY'], true))
			{
				$barrierPinJob = Container::getHcmLinkJobRepository()->getByIdForUpdate($state['taskId'], false);
				$freshState = $recovery->stateByJob($barrierPinJob, $context);
				if (!in_array($freshState['state'], ['PIN_PENDING', 'PIN_READY'], true))
				{
					$this->connection->rollbackTransaction();
					$transactionStarted = false;

					return $recovery->retryError();
				}
				if ($freshState['state'] === 'PIN_READY' && hash_equals((string)$freshState['pin'], $pin))
				{
					$pinJob = $barrierPinJob;
				}
			}
			if ($pin !== null && $pinJob === null && $recovery->isKnownUnavailablePin($context, $pin))
			{
				$transactionStarted = false;
				$this->rollbackRejectedRequest();

				return (new Result())->addError(new Error('PIN is no longer reusable', 'PIN_NOT_REUSABLE'));
			}
			$key = $this->buildRequestThrottleKey(
				$pin === null ? 'pin_request' : 'document_request', $userId, $companyId, $employeeId, $type,
			);
			if (!$this->acquireProtectedRequestSlot($key, self::PIN_THROTTLE_SECONDS))
			{
				$this->connection->rollbackTransaction();
				$transactionStarted = false;

				return (new Result())->addError(new Error('Too many payroll requests', 'TOO_MANY_REQUESTS'));
			}
			$job = $this->createOperationJob($context, $pin, $recovery);
			$repository = Container::getHcmLinkJobRepository();
			if ($supersededJob?->status === JobStatus::DONE)
			{
				// A status-only completion is still waiting for its payload.
				$repository->updateSalaryVacationMetadata($supersededJob->id, ['supersededAt' => time()]);
			}
			elseif ($supersededJob !== null)
			{
				$repository->applySalaryVacationResult($supersededJob->id, [], JobStatus::EXPIRED);
			}
			$job = $repository->add($job);
			if ($pin === null)
			{
				$job->settingsData->documentIdByEmployeeId = [$employeeId => $job->id];
				$job->settingsData->salaryVacationRecovery['pinJobId'] = $job->id;
				$repository->update($job);
			}
			else
			{
				$patch = ['documentJobId' => $job->id, 'attemptBarrierId' => $job->id];
				if ($pinJob !== null)
				{
					$patch['pinJobId'] = $pinJob->id;
					$patch['pinReservedAt'] = time();
				}
				if ($barrierPinJob !== null)
				{
					$repository->updateSalaryVacationMetadata($barrierPinJob->id, [
						'documentJobId' => $job->id,
						'pinReservedAt' => time(),
						'attemptBarrierId' => $job->id,
					]);
				}
				$repository->updateSalaryVacationMetadata($job->id, $patch);
				$job->settingsData->salaryVacationRecovery = array_replace(
					$job->settingsData->salaryVacationRecovery, $patch,
				);
			}
			$this->connection->commitTransaction();
			$transactionStarted = false;

			// An uncertain send is durable: recovery resumes this job and never resends its event.
			try
			{
				Container::getHcmLinkJobKillerService()->plan();
				Container::getHcmLinkJobService()->sendJob($job);
			}
			catch (\Throwable)
			{
				return new JobServiceResult($job);
			}

			return new JobServiceResult($job);
		}
		catch (\Throwable)
		{
			if ($transactionStarted)
			{
				$this->connection->rollbackTransaction();
			}

			return $recovery->retryError();
		}
		finally
		{
			$this->connection->unlock($lock);
		}
	}

	private function rollbackRejectedRequest(): void
	{
		try
		{
			$this->connection->rollbackTransaction();
		}
		catch (TransactionException $exception)
		{
			// MySQL reports the rollback to an enclosing transaction's savepoint after it succeeds.
			if ($exception->getMessage() !== 'Nested rollbacks are unsupported.')
			{
				throw $exception;
			}
		}
	}

	private function existingOperationResult(
		array $state,
		bool $pinRequest,
		SalaryVacationRecoveryService $recovery,
	): Result|JobServiceResult|null
	{
		if ($state['state'] === 'OPERATION_BUSY')
		{
			return (new Result())->addError(new Error('Another payroll operation is pending', 'OPERATION_BUSY'));
		}
		$hasDocument = in_array($state['state'], ['REPORT_PENDING', 'REPORT_READY'], true);
		if ($hasDocument && $pinRequest)
		{
			return $recovery->retryError();
		}
		$hasPin = in_array($state['state'], ['PIN_PENDING', 'PIN_READY'], true);
		if ($hasDocument || ($hasPin && $pinRequest))
		{
			$job = Container::getHcmLinkJobRepository()->getByIdForUpdate($state['taskId'], false);

			return $job !== null ? new JobServiceResult($job) : $recovery->retryError();
		}

		return null;
	}

	private function createOperationJob(
		array $context,
		?string $pin,
		SalaryVacationRecoveryService $recovery,
	): Job
	{
		$mapping = $context['mapping'];
		$output = [
			'company' => $mapping['myCompanyId'],
			'companyUid' => $mapping['companyCode'],
			'employees' => [$mapping['employeeCode']],
			'persons' => [$mapping['personCode']],
			'date' => (new DateTime())->format(\DateTimeInterface::ATOM),
			'type' => $context['scope']['type'],
		];
		if ($pin !== null)
		{
			$output['pin'] = $pin;
			$output['fields'] = array_values(array_unique(array_column($context['documentFields'], 'code')));
			if ($context['scope']['period'] !== null)
			{
				$output['period'] = [
					'month' => $context['scope']['period']['month'],
					'year' => $context['scope']['period']['year'],
				];
			}
		}

		return new Job(
			companyId: $context['scope']['companyId'],
			type: $pin === null ? JobType::PIN_REQUEST : JobType::SALARY_VACATION_REQUEST,
			outputData: $output,
			settingsData: new SettingsData(
				documentIdByEmployeeId: [$context['scope']['employeeId'] => 0],
				salaryVacationRecovery: $recovery->createMetadata($context, $pin === null),
			),
		);
	}

	private function recovery(): SalaryVacationRecoveryService
	{
		return new SalaryVacationRecoveryService(connection: $this->connection);
	}

	/**
	 * Returns the job status and field values received from 1C.
	 *
	 * @return array{job: ?array, isActual: bool, values: list<array>}
	 */
	public function getResult(int $jobId, int $entityId): array
	{
		$job = Container::getHcmLinkJobRepository()->getById($jobId);

		return $this->getResultByJob($job, $entityId);
	}

	private function getResultByJob(?Job $job, int $entityId): array
	{
		if ($job?->type === JobType::SALARY_VACATION_REQUEST
			&& in_array(0, $job->settingsData?->documentIdByEmployeeId ?? [], true)
			&& ($job->settingsData?->documentIdByEmployeeId[$entityId] ?? null) !== 0)
		{
			return ['job' => null, 'isActual' => false, 'values' => []];
		}
		$resultEntityId = $job?->type === JobType::FIELD_VALUES
			? $entityId
			: ($job?->settingsData?->documentIdByEmployeeId[$entityId] ?? $entityId);

		$fieldIds = [];
		$pinFieldIds = [];
		if ($job !== null && in_array($job->type, [JobType::FIELD_VALUES, JobType::SALARY_VACATION_REQUEST], true))
		{
			$requestedUids = (array)($job->outputData['fields'] ?? []);
			/** @var Field $field */
			foreach (Container::getHcmLinkFieldRepository()->getByCompany($job->companyId) as $field)
			{
				if (in_array($field->field, $requestedUids, true))
				{
					$fieldIds[] = $field->id;
					if ($field->field === PinService::FIELD_CODE)
					{
						$pinFieldIds[] = $field->id;
					}
				}
			}
		}

		$values = [];
		$isActual = false;
		if (!empty($fieldIds))
		{
			if ($job?->type === JobType::SALARY_VACATION_REQUEST && $resultEntityId === 0)
			{
				$isActual = true;
				foreach ($fieldIds as $fieldId)
				{
					$snapshot = $job->inputData['fieldValues'][$entityId][$fieldId] ?? null;
					if ($snapshot === null)
					{
						$isActual = false;

						continue;
					}

					if ($snapshot['expiredAt'] <= time())
					{
						$isActual = false;
					}
					$values[] = (new FieldValue(
						entityId: $entityId,
						fieldId: $fieldId,
						value: $snapshot['value'],
						createdAt: DateTime::createFromTimestamp($snapshot['createdAt']),
						expiredAt: DateTime::createFromTimestamp($snapshot['expiredAt']),
					))->toArray();
				}
			}
			else
			{
				$fieldValueResult = Container::getHcmLinkFieldValueService()
					->getFieldValue([$resultEntityId], $fieldIds)
				;

				if ($fieldValueResult instanceof GetFieldValueResult)
				{
					// Derive freshness from each value because the shared isActual flag has different semantics.
					$isActual = $fieldValueResult->collection->count() === count($fieldIds);
					foreach ($fieldValueResult->collection as $fieldValue)
					{
						if (in_array($fieldValue->fieldId, $pinFieldIds, true))
						{
							$expiresAt = PinService::getExpiresAt($fieldValue, $job);
							if ($expiresAt <= time())
							{
								$isActual = false;

								continue;
							}
							$fieldValue = clone $fieldValue;
							$fieldValue->expiredAt = DateTime::createFromTimestamp($expiresAt);
						}
						if ($fieldValue->expiredAt === null || $fieldValue->expiredAt->getTimestamp() <= time())
						{
							$isActual = false;
						}
						$values[] = $fieldValue->toArray();
					}
				}
			}
		}

		$jobArray = $job?->toArray();
		// Do not expose the one-time PIN stored in outputData for transport to 1C.
		if (isset($jobArray['outputData']['pin']))
		{
			unset($jobArray['outputData']['pin']);
		}

		return [
			'job' => $jobArray,
			'isActual' => $isActual,
			'values' => $values,
		];
	}

	/**
	 * Returns the current PIN field value for development diagnostics.
	 */
	public function getPin(int $companyId, int $employeeId, ?Job $job = null): ?string
	{
		$pinField = Container::getHcmLinkFieldRepository()->getByUnique($companyId, PinService::FIELD_CODE);
		if ($pinField === null)
		{
			return null;
		}

		$resultEntityId = $job?->settingsData?->documentIdByEmployeeId[$employeeId] ?? $employeeId;
		$result = Container::getHcmLinkFieldValueService()->getFieldValue([$resultEntityId], [$pinField->id]);
		if (!$result instanceof GetFieldValueResult)
		{
			return null;
		}

		$value = $result->collection->getFirst();
		if (
			$value === null
			|| PinService::getExpiresAt($value, $job) <= time()
		)
		{
			return null;
		}

		return (string)$value->value;
	}

	/** Returns the legacy status keys together with the validated recovery state. */
	public function getStatus(int $taskId, int $companyId, Employee $employee, ?int $userId = null): array
	{
		$repository = Container::getHcmLinkJobRepository();
		$job = $repository->getById($taskId);
		$unavailable = ['status' => JobStatus::EXPIRED->name, 'jobId' => $taskId];
		if ($job === null || $job->companyId !== $companyId || !$this->isJobForEmployee($job, $employee))
		{
			return $unavailable;
		}
		$metadata = $job->settingsData?->salaryVacationRecovery;
		$type = $this->resolvePayrollType((string)($metadata['scope']['type'] ?? $job->outputData['type'] ?? ''));
		$userId ??= (int)\Bitrix\Main\Engine\CurrentUser::get()->getId();
		if ($type === null || !is_array($metadata))
		{
			return $unavailable;
		}
		$period = $metadata['scope']['period'] ?? null;
		// PIN metadata has no period; a status read needs no document scope discovery.
		$recovery = $this->recovery();
		$context = $recovery->resolveContext(
			$userId, $companyId, (int)$employee->id, $type,
			$period['month'] ?? null, $period['year'] ?? null, $job->type === JobType::PIN_REQUEST,
		);
		if ($context instanceof Result || !$recovery->matchesIdentity($metadata, $context))
		{
			return $unavailable;
		}
		try
		{
			$state = $recovery->recoverStatusContext($context);
			$fresh = $repository->getById($taskId);
			if ($fresh === null)
			{
				return $unavailable;
			}
			if ($state['taskId'] === $taskId
				&& $fresh->id === $taskId
				&& $fresh->type === JobType::PIN_REQUEST
				&& $fresh->status->isFinished()
				&& $state['state'] === 'PIN_PENDING')
			{
				// A callback committed after recovery released the job lock. Recheck the current generation.
				$state = $recovery->recoverStatusContext($context);
			}
			if ($job->type === JobType::PIN_REQUEST && $state['taskId'] !== $taskId)
			{
				$state = $recovery->response($context, 'TERMINAL', $fresh) + ['reason' => 'consumed'];
			}
			elseif ($state['taskId'] !== $taskId)
			{
				$state = $recovery->response($context, 'TERMINAL', $fresh) + ['reason' => 'expired'];
				$state['jobStatus'] = JobStatus::EXPIRED->name;
			}
			elseif ($fresh?->id === $taskId
				&& $fresh->type === JobType::SALARY_VACATION_REQUEST
				&& $fresh->status->isFinished()
				&& $state['state'] === 'REPORT_PENDING')
			{
				$documentState = $recovery->stateByJob($fresh, $context);
				if ($documentState['taskId'] === $taskId)
				{
					$state = $documentState;
				}
			}

			return [
				'status' => $state['jobStatus'] ?? JobStatus::EXPIRED->name,
				'jobId' => $taskId,
				'finishedAt' => in_array($state['state'], ['PIN_PENDING', 'REPORT_PENDING'], true)
					? null
					: $fresh->finishedAt?->format(\DateTimeInterface::ATOM),
			] + $state;
		}
		catch (\Throwable)
		{
			return $unavailable;
		}
	}

	private function isJobForEmployee(Job $job, Employee $employee): bool
	{
		if (!in_array($job->type, [JobType::PIN_REQUEST, JobType::FIELD_VALUES, JobType::SALARY_VACATION_REQUEST], true))
		{
			return false;
		}

		return in_array($employee->code, (array)($job->outputData['employees'] ?? []), true);
	}

	private function resolvePayrollType(string $type): ?PayrollType
	{
		$type = mb_strtoupper($type);
		foreach (PayrollType::cases() as $payrollType)
		{
			if ($payrollType->name === $type)
			{
				return $payrollType;
			}
		}

		return null;
	}

	private function buildRequestThrottleKey(
		string $requestType,
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
	): string
	{
		return implode('.', [
			'humanresources',
			'hcmlink',
			'salary_vacation',
			$requestType,
			$userId,
			$companyId,
			$employeeId,
			$type->value,
		]);
	}

	private function acquireProtectedRequestSlot(string $key, int $ttl): bool
	{
		try
		{
			return !$this->storage->has($key) && $this->storage->set($key, true, $ttl);
		}
		catch (StorageException)
		{
			return false;
		}
	}
}
