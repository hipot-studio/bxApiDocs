<?php

namespace Bitrix\HumanResources\Service\HcmLink;

use Bitrix\HumanResources\Contract\Repository\HcmLink\JobRepository;
use Bitrix\HumanResources\Item\HcmLink\FieldValue;
use Bitrix\HumanResources\Item\HcmLink\Job;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\HcmLink\JobStatus;
use Bitrix\HumanResources\Type\HcmLink\JobType;
use Bitrix\HumanResources\Type\HcmLink\PayrollType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\Main\Type\DateTime;

/** Resolves a payroll operation against its current owner, schema and durable jobs. */
class SalaryVacationRecoveryService
{
	private const PIN_RESPONSE_TIMEOUT_SECONDS = 90;
	private const DOCUMENT_RESPONSE_TIMEOUT_SECONDS = 300;

	private readonly JobRepository $jobs;
	private readonly Connection $connection;

	public function __construct(?JobRepository $jobs = null, ?Connection $connection = null)
	{
		$this->jobs = $jobs ?? Container::getHcmLinkJobRepository();
		$this->connection = $connection ?? Application::getConnection();
	}

	/** Reads the current operation without creating jobs or changing reservations. */
	public function recover(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		?int $month = null,
		?int $year = null,
	): Result|array
	{
		$context = $this->resolveContext($userId, $companyId, $employeeId, $type, $month, $year);
		if ($context instanceof Result)
		{
			return $context;
		}

		try
		{
			return $this->recoverContext($context);
		}
		catch (\Throwable)
		{
			return $this->retryError();
		}
	}

	/** Builds a server-owned identity; missing salary periods are allowed only for old PIN clients. */
	public function resolveContext(
		int $userId,
		int $companyId,
		int $employeeId,
		PayrollType $type,
		?int $month = null,
		?int $year = null,
		bool $allowMissingPeriod = false,
	): Result|array
	{
		$period = null;
		if ($type->isPeriodRequired())
		{
			if ($allowMissingPeriod && $month === null && $year === null)
			{
				$period = null;
			}
			elseif (!$this->isValidSalaryPeriod($month, $year))
			{
				return (new Result())->addError(new Error('Invalid payroll period', 'INVALID_PERIOD'));
			}
			else
			{
				$period = ['year' => $year, 'month' => $month];
			}
		}

		$company = Container::getHcmLinkCompanyRepository()->getById($companyId);
		$persons = Container::getHcmLinkPersonRepository()->getByUserIdsAndGroupByCompanyId($userId);
		$person = $persons[$companyId] ?? null;
		if ($userId <= 0 || $company?->id !== $companyId || $person?->id === null || $person->userId !== $userId)
		{
			return $this->accessError();
		}
		$employee = null;
		foreach (Container::getHcmLinkEmployeeRepository()->getByPersonId($person->id) as $candidate)
		{
			if ($candidate->id === $employeeId && $candidate->personId === $person->id)
			{
				$employee = $candidate;

				break;
			}
		}
		if ($employee === null)
		{
			return $this->accessError();
		}

		$fields = [];
		$documentFields = [];
		$pinFieldId = null;
		foreach (Container::getHcmLinkFieldRepository()->getByCompany($companyId) as $field)
		{
			$isPin = $field->field === PinService::FIELD_CODE;
			$isDocument = $type->getDocumentFieldCode() !== null
				? $field->field === $type->getDocumentFieldCode()
				: (!$isPin && $field->entityType === $type->getFieldEntityType());
			if ($field->id === null || (!$isPin && !$isDocument))
			{
				continue;
			}
			$entry = ['id' => $field->id, 'code' => $field->field, 'entityType' => $field->entityType->name];
			$fields[$field->id] = $entry;
			if ($isDocument)
			{
				$documentFields[$field->id] = $entry;
			}
			if ($isPin)
			{
				$pinFieldId = $field->id;
			}
		}
		ksort($fields, SORT_NUMERIC);
		ksort($documentFields, SORT_NUMERIC);
		$mapping = [
			'portal' => (string)\CMain::GetServerUniqID(),
			'companyId' => $companyId,
			'companyCode' => $company->code,
			'myCompanyId' => $company->myCompanyId,
			'personId' => $person->id,
			'personCode' => $person->code,
			'employeeId' => $employeeId,
			'employeeCode' => $employee->code,
		];
		$scope = [
			'companyId' => $companyId,
			'employeeId' => $employeeId,
			'type' => strtolower($type->name),
			'period' => $period,
		];

		return [
			'ownerUserId' => $userId,
			'mapping' => $mapping,
			'scope' => $scope,
			'fields' => array_values($fields),
			'documentFields' => array_values($documentFields),
			'pinFieldId' => $pinFieldId,
			'operationHash' => hash('sha256', json_encode([
				$mapping['portal'], $userId, $companyId, $employeeId, $scope['type'],
			], JSON_THROW_ON_ERROR)),
		];
	}

	/** Creates the immutable metadata saved before an external event is dispatched. */
	public function createMetadata(array $context, bool $pin): array
	{
		$scope = $context['scope'];
		if ($pin)
		{
			$scope['period'] = null;
		}

		return [
			'version' => 1,
			'operationHash' => $context['operationHash'],
			'ownerUserId' => $context['ownerUserId'],
			'mapping' => $context['mapping'],
			'scope' => $scope,
			'fields' => $context['fields'],
			'pinJobId' => null,
			'documentJobId' => null,
			'pinReservedAt' => null,
			'pinNotificationAttemptedAt' => null,
			'attemptBarrierId' => null,
		];
	}

	/**
	 * Discovers candidates using lightweight keyset pages and validates secrets on a fresh row.
	 * Commands can require that no other period is pending before starting a new generation.
	 */
	public function recoverContext(
		array $context,
		?DateTime $legacyCutoff = null,
		bool $lockPinValue = false,
		bool $requireExclusive = false,
	): array
	{
		return $this->selectContext(
			$context, false, $legacyCutoff, $lockPinValue, $requireExclusive,
		);
	}

	/** Reads status without collecting command-side recovery work. */
	public function recoverStatusContext(array $context): array
	{
		return $this->selectContext($context, false, statusRead: true);
	}

	/** Selects the current owned notification without bypassing owned generation barriers. */
	public function recoverNotificationContext(array $context): array
	{
		return $this->selectContext($context, true);
	}

	private function selectContext(
		array $context,
		bool $notification,
		?DateTime $legacyCutoff = null,
		bool $lockPinValue = false,
		bool $requireExclusive = false,
		bool $statusRead = false,
	): array
	{
		$latestDocumentState = null;
		$pendingDocument = null;
		$latestValidPin = null;
		$busy = null;
		$barrierId = 0;
		$latestPinId = 0;
		$latestExactDocumentId = 0;
		$beforeId = null;
		$legacyCutoff ??= (new DateTime())->add(JobKillerService::TTL);
		do
		{
			$page = $this->jobs->listRecoveryCandidates(
				$context['scope']['companyId'],
				[JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST],
				$context['operationHash'],
				$beforeId,
			);
			foreach ($page as $row)
			{
				$beforeId = (int)$row['ID'];
				$metadata = $row['SETTINGS_DATA']['salaryVacationRecovery'] ?? null;
				$status = JobStatus::tryFrom((int)$row['STATUS']) ?? JobStatus::UNKNOWN;
				$isDocument = (int)$row['TYPE'] === JobType::SALARY_VACATION_REQUEST->value;
				if (!is_array($metadata) || !$this->matchesOperation($metadata, $context))
				{
					continue;
				}
				$exactDocument = $isDocument && $this->matchesScope($metadata['scope'] ?? [], $context['scope']);
				if ($isDocument)
				{
					$barrierId = max($barrierId, (int)$row['ID'], (int)($metadata['attemptBarrierId'] ?? 0));
					if ($exactDocument)
					{
						$latestExactDocumentId = max($latestExactDocumentId, (int)$row['ID']);
					}
				}
				else
				{
					$latestPinId = max($latestPinId, (int)$row['ID']);
				}
				if (!$this->matchesIdentity($metadata, $context))
				{
					if (!$status->isFinished())
					{
						$busy = 'unverifiable_pending';
					}

					continue;
				}
				if (!$isDocument)
				{
					if ($latestValidPin === null || $beforeId > (int)$latestValidPin['ID'])
					{
						$latestValidPin = $row;
					}

					continue;
				}
				if ($exactDocument && $beforeId !== $latestExactDocumentId)
				{
					continue;
				}
				if (!$exactDocument && (in_array($status, [JobStatus::CANCELED, JobStatus::EXPIRED], true)
					|| ($status === JobStatus::DONE
						&& self::isLegacyPayrollExpired($row['UPDATED_AT'] ?? null, $legacyCutoff))))
				{
					continue;
				}
				$period = $metadata['scope']['period'] ?? null;
				$documentContext = $context;
				$documentContext['scope']['period'] = $period;
				if (!$exactDocument && ($context['scope']['type'] !== 'salary' || !is_array($period)
					|| !$this->isValidSalaryPeriod($period['month'] ?? null, $period['year'] ?? null)))
				{
					continue;
				}
				if (!$exactDocument && !$status->isFinished()
					&& !self::isLegacyPayrollExpired($row['UPDATED_AT'] ?? null, $legacyCutoff))
				{
					$busy ??= 'other_period_pending';

					continue;
				}
				$documentState = $this->readCandidate($row, $documentContext, $barrierId);
				if ($exactDocument)
				{
					$latestDocumentState = $documentState;
				}
				if ($documentState['state'] === 'REPORT_PENDING')
				{
					if (!$exactDocument)
					{
						$busy ??= 'other_period_pending';

						continue;
					}
					$pendingDocument = $documentState;
					if ($statusRead)
					{
						return $pendingDocument;
					}
				}
			}
		}
		while (count($page) === 100);

		$legacyBusy = !$notification && $this->hasUnverifiablePending($context, $legacyCutoff);
		if ($pendingDocument !== null && (!$requireExclusive || (!$legacyBusy && $busy === null)))
		{
			return $pendingDocument;
		}
		if (($latestDocumentState['state'] ?? null) === 'REPORT_READY')
		{
			return $latestDocumentState;
		}
		if ($legacyBusy || $busy !== null)
		{
			return $this->response($context, 'OPERATION_BUSY') + [
				'reason' => $legacyBusy ? 'unverifiable_pending' : $busy,
			];
		}
		if ($latestValidPin !== null && (int)$latestValidPin['ID'] === $latestPinId && $latestPinId > $barrierId)
		{
			// A newer terminal PIN is a barrier to every older generation.
			return $this->readCandidate($latestValidPin, $context, $barrierId, $lockPinValue);
		}
		return $latestDocumentState ?? $this->response($context, 'NONE');
	}

	/** Checks the full current metadata, including the exact requested field set. */
	public function matchesIdentity(array $metadata, array $context): bool
	{
		return $this->matchesOperation($metadata, $context)
			&& array_key_exists('pinReservedAt', $metadata)
			&& array_key_exists('documentJobId', $metadata)
			&& ($metadata['mapping'] ?? null) === $context['mapping']
			&& ($metadata['fields'] ?? null) === $context['fields']
			&& ($metadata['scope']['companyId'] ?? null) === $context['scope']['companyId']
			&& ($metadata['scope']['employeeId'] ?? null) === $context['scope']['employeeId']
			&& ($metadata['scope']['type'] ?? null) === $context['scope']['type'];
	}

	private function matchesOperation(array $metadata, array $context): bool
	{
		return ($metadata['version'] ?? null) === 1
			&& ($metadata['operationHash'] ?? null) === $context['operationHash']
			&& ($metadata['ownerUserId'] ?? null) === $context['ownerUserId'];
	}

	private function matchesScope(array $scope, array $expected): bool
	{
		return ($scope['companyId'] ?? null) === $expected['companyId']
			&& ($scope['employeeId'] ?? null) === $expected['employeeId']
			&& ($scope['type'] ?? null) === $expected['type']
			&& ($scope['period'] ?? null) === $expected['period'];
	}

	private function isValidSalaryPeriod(mixed $month, mixed $year): bool
	{
		return is_int($month) && $month >= 1 && $month <= 12 && is_int($year) && $year >= 2000;
	}

	private function hasUnverifiablePending(array $context, ?DateTime $cutoff): bool
	{
		$cutoff ??= (new DateTime())->add(JobKillerService::TTL);
		$beforeId = null;
		do
		{
			$page = $this->jobs->listPendingRecoveryCandidates(
				$context['scope']['companyId'], [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], $beforeId,
			);
			foreach ($page as $row)
			{
				$beforeId = (int)$row['ID'];
				$metadata = $row['SETTINGS_DATA']['salaryVacationRecovery'] ?? null;
				if (is_array($metadata) && ($metadata['version'] ?? null) === 1)
				{
					continue;
				}
				if (self::isLegacyPayrollExpired($row['UPDATED_AT'] ?? null, $cutoff))
				{
					continue;
				}
				$output = $row['OUTPUT_DATA'] ?? [];
				if (in_array($context['mapping']['employeeCode'], (array)($output['employees'] ?? []), true)
					&& ($output['type'] ?? null) === $context['scope']['type'])
				{
					return true;
				}
			}
		}
		while (count($page) === 100);

		return false;
	}

	/** Uses the existing killer threshold; unverifiable timestamps remain blocking. */
	public static function isLegacyPayrollExpired(mixed $updatedAt, ?DateTime $cutoff = null): bool
	{
		return $updatedAt instanceof DateTime
			&& $updatedAt->getTimestamp() < ($cutoff ?? (new DateTime())->add(JobKillerService::TTL))->getTimestamp();
	}

	/** Called only by an explicit command inside its operation lock and transaction. */
	public function cancelExpiredLegacyPayrollJobs(array $context): DateTime
	{
		$cutoff = (new DateTime())->add(JobKillerService::TTL);
		$beforeId = null;
		do
		{
			$page = $this->jobs->listPendingRecoveryCandidates(
				$context['scope']['companyId'], [JobType::PIN_REQUEST, JobType::SALARY_VACATION_REQUEST], $beforeId,
			);
			foreach ($page as $row)
			{
				$beforeId = (int)$row['ID'];
				$metadata = $row['SETTINGS_DATA']['salaryVacationRecovery'] ?? null;
				$output = $row['OUTPUT_DATA'] ?? [];
				if ((!is_array($metadata) || ($metadata['version'] ?? null) !== 1)
					&& in_array($context['mapping']['employeeCode'], (array)($output['employees'] ?? []), true)
					&& ($output['type'] ?? null) === $context['scope']['type']
					&& self::isLegacyPayrollExpired($row['UPDATED_AT'] ?? null, $cutoff))
				{
					$this->jobs->cancelExpiredLegacyPayrollJob((int)$row['ID'], $context, $cutoff);
				}
			}
		}
		while (count($page) === 100);

		return $cutoff;
	}

	private function readCandidate(array $row, array $context, int $barrierId, bool $lockPinValue = false): array
	{
		$this->connection->startTransaction();
		try
		{
			$job = $this->jobs->getByIdForUpdate((int)$row['ID'], false);
			$result = $this->stateByJob($job, $context, $barrierId, $lockPinValue);
			$this->connection->commitTransaction();

			return $result;
		}
		catch (\Throwable $exception)
		{
			$this->connection->rollbackTransaction();

			throw $exception;
		}
	}

	/** Evaluates the selected row. To lock its PIN slot, hold the job row lock first. */
	public function stateByJob(?Job $job, array $context, int $barrierId = 0, bool $lockPinValue = false): array
	{
		$metadata = $job?->settingsData?->salaryVacationRecovery;
		if ($job === null || $job->companyId !== $context['scope']['companyId']
			|| !is_array($metadata) || !$this->matchesIdentity($metadata, $context))
		{
			return $this->response($context, 'NONE');
		}
		if ($job->type === JobType::PIN_REQUEST)
		{
			if (($metadata['scope']['period'] ?? null) !== null || ($metadata['pinJobId'] ?? null) !== $job->id)
			{
				return $this->response($context, 'NONE');
			}
			if ($job->id <= $barrierId || $metadata['pinReservedAt'] !== null || $metadata['documentJobId'] !== null)
			{
				return $this->response($context, 'TERMINAL', $job) + ['reason' => 'consumed'];
			}
		}
		elseif ($job->type !== JobType::SALARY_VACATION_REQUEST
			|| !$this->matchesScope($metadata['scope'] ?? [], $context['scope'])
			|| ($metadata['documentJobId'] ?? null) !== $job->id
			|| ($job->settingsData?->documentIdByEmployeeId[$context['scope']['employeeId']] ?? null) !== 0)
		{
			return $this->response($context, 'NONE');
		}
		if (($metadata['supersededAt'] ?? null) !== null || $job->status === JobStatus::EXPIRED)
		{
			return $this->expiredResponse($context, $job);
		}
		if ($job->status === JobStatus::CANCELED)
		{
			$result = $this->response($context, 'TERMINAL', $job) + ['reason' => 'canceled'];
			$errorCode = $job->inputData['payrollErrorCode'] ?? null;
			if ($job->type === JobType::SALARY_VACATION_REQUEST
				&& is_int($errorCode) && $errorCode >= 1 && $errorCode <= 13)
			{
				$result['errorCode'] = $errorCode;
			}

			return $result;
		}

		if ($job->type === JobType::PIN_REQUEST)
		{
			$now = time();
			$longWait = $job->createdAt !== null
				&& $job->createdAt->getTimestamp() <= $now - self::PIN_RESPONSE_TIMEOUT_SECONDS;
			if (self::isPinRequestExpired($job, $now))
			{
				return $this->expiredResponse($context, $job);
			}
			if ($job->status === JobStatus::DONE || $longWait)
			{
				$value = $this->getPinSlot($job, $context, $lockPinValue);
				if ($value !== null)
				{
					$expiresAt = PinService::getExpiresAt($value, $job);
					if ($expiresAt <= $now)
					{
						return $this->expiredResponse($context, $job);
					}
					if ($job->status === JobStatus::DONE && (string)$value->value !== '')
					{
						return $this->response($context, 'PIN_READY', $job) + [
							'pin' => (string)$value->value,
							'pinExpiresAt' => $expiresAt,
						];
					}
				}
			}

			return $this->pendingResponse($context, $job, 'PIN_PENDING', $longWait);
		}

		$report = $job->status === JobStatus::DONE ? $this->readReportSnapshot($job, $context) : null;
		if ($report !== null)
		{
			if ($report['reportExpiresAt'] <= time())
			{
				return $this->expiredResponse($context, $job);
			}
			if (trim($report['documentHtml']) === '')
			{
				return $this->response($context, 'TERMINAL', $job) + ['reason' => 'empty_report'];
			}

			return $this->response($context, 'REPORT_READY', $job) + $report;
		}
		if (self::isLegacyPayrollExpired($job->updatedAt))
		{
			return $this->expiredResponse($context, $job);
		}

		return $this->pendingResponse(
			$context, $job, 'REPORT_PENDING',
			$job->createdAt !== null
				&& $job->createdAt->getTimestamp() <= time() - self::DOCUMENT_RESPONSE_TIMEOUT_SECONDS,
		);
	}

	private function readReportSnapshot(Job $job, array $context): ?array
	{
		$expiresAt = null;
		$html = null;
		foreach ($context['documentFields'] as $field)
		{
			$value = $job->inputData['fieldValues'][$context['scope']['employeeId']][$field['id']] ?? null;
			if (!is_array($value) || !isset($value['value'], $value['createdAt'], $value['expiredAt'])
				|| !is_int($value['expiredAt']))
			{
				return null;
			}
			$expiresAt = $expiresAt === null ? $value['expiredAt'] : min($expiresAt, $value['expiredAt']);
			$html ??= (string)$value['value'];
		}

		return $expiresAt === null ? null : ['documentHtml' => $html, 'reportExpiresAt' => $expiresAt];
	}

	public static function isPinRequestExpired(Job $job, ?int $now = null): bool
	{
		return $job->type === JobType::PIN_REQUEST && $job->createdAt !== null
			&& $job->createdAt->getTimestamp() <= ($now ?? time()) - PinService::LIFETIME_SECONDS;
	}

	private function pendingResponse(array $context, Job $job, string $state, bool $longWait): array
	{
		$pending = $this->response($context, $state, $job) + ['longWait' => $longWait];
		if ($job->status === JobStatus::DONE)
		{
			// 1C can send job.update before field.value.set.
			$pending['jobStatus'] = JobStatus::IN_PROGRESS->name;
		}

		return $pending;
	}

	private function expiredResponse(array $context, Job $job): array
	{
		$expired = $this->response($context, 'TERMINAL', $job) + ['reason' => 'expired'];
		$expired['jobStatus'] = JobStatus::EXPIRED->name;

		return $expired;
	}

	/** Reads a live PIN exclusively from this generation's isolated field-value slot. */
	public function getPinValue(Job $job, array $context, bool $forUpdate = false): ?FieldValue
	{
		$value = $this->getPinSlot($job, $context, $forUpdate);
		if ($value === null)
		{
			return null;
		}
		$expiresAt = PinService::getExpiresAt($value, $job);
		if ($expiresAt <= time())
		{
			return null;
		}
		$value = clone $value;
		$value->expiredAt = DateTime::createFromTimestamp($expiresAt);

		return $value;
	}

	private function getPinSlot(Job $job, array $context, bool $forUpdate): ?FieldValue
	{
		$employeeId = $context['scope']['employeeId'];
		if ($context['pinFieldId'] === null
			|| ($job->settingsData?->documentIdByEmployeeId[$employeeId] ?? null) !== $job->id)
		{
			return null;
		}
		$value = Container::getHcmLinkFieldValueRepository()->getByUnique(
			$job->id,
			$context['pinFieldId'],
			forUpdate: $forUpdate,
		);

		return $value?->entityId === $job->id && $value->fieldId === $context['pinFieldId'] ? $value : null;
	}

	/** Called under the operation lock after ruling out the current reusable generation. */
	public function isKnownUnavailablePin(array $context, string $pin): bool
	{
		$beforeId = null;
		do
		{
			$page = $this->jobs->listRecoveryCandidates(
				$context['scope']['companyId'], [JobType::PIN_REQUEST], $context['operationHash'], $beforeId,
			);
			foreach ($page as $row)
			{
				$beforeId = (int)$row['ID'];
				$job = $this->jobs->getByIdForUpdate($beforeId, false);
				$metadata = $job?->settingsData?->salaryVacationRecovery;
				if ($job?->type !== JobType::PIN_REQUEST || !is_array($metadata)
					|| !$this->matchesOperation($metadata, $context)
					|| ($metadata['pinJobId'] ?? null) !== $job->id
					|| ($metadata['scope']['period'] ?? null) !== null)
				{
					continue;
				}
				$pinContext = $context;
				$pinContext['pinFieldId'] = null;
				foreach ($metadata['fields'] ?? [] as $field)
				{
					if (($field['code'] ?? null) === PinService::FIELD_CODE && is_int($field['id'] ?? null))
					{
						$pinContext['pinFieldId'] = $field['id'];

						break;
					}
				}
				// Expired owned PINs must not fall through as manually entered legacy PINs.
				$value = $pinContext['pinFieldId'] === null ? null
					: Container::getHcmLinkFieldValueRepository()->getByUnique($job->id, $pinContext['pinFieldId']);
				if ($value?->entityId === $job->id && $value->fieldId === $pinContext['pinFieldId']
					&& ($job->settingsData?->documentIdByEmployeeId[$context['scope']['employeeId']] ?? null) === $job->id
					&& $value->expiredAt !== null && $value->expiredAt->getTimestamp() > time()
					&& hash_equals((string)$value->value, $pin))
				{
					return true;
				}
			}
		}
		while (count($page) === 100);

		return false;
	}

	public function response(array $context, string $state, ?Job $job = null): array
	{
		return [
			'version' => 1,
			'scope' => $context['scope'],
			'serverTime' => time(),
			'state' => $state,
			'taskId' => $job?->id,
			'jobStatus' => $job?->status->name,
		];
	}

	public function retryError(): Result
	{
		return (new Result())->addError(new Error('Retry recovery before requesting again', 'RECOVERY_RETRY_REQUIRED'));
	}

	private function accessError(): Result
	{
		return (new Result())->addError(new Error('Access denied', 'ACCESS_DENIED'));
	}
}
