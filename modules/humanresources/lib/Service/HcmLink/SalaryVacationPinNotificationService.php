<?php

namespace Bitrix\HumanResources\Service\HcmLink;

use Bitrix\HumanResources\Item\HcmLink\Employee;
use Bitrix\HumanResources\Service\Container;
use Bitrix\HumanResources\Type\HcmLink\JobStatus;
use Bitrix\HumanResources\Type\HcmLink\JobType;
use Bitrix\HumanResources\Type\HcmLink\PayrollType;
use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Result;

class SalaryVacationPinNotificationService
{
	private readonly Connection $connection;

	public function __construct(
		private readonly PinNotifier $notifier,
		?Connection $connection = null,
	)
	{
		$this->connection = $connection ?? Application::getConnection();
	}

	/** Claims an initial attempt only for the current unused server-owned generation. */
	public function deliverInitial(int $taskId): void
	{
		$jobs = Container::getHcmLinkJobRepository();
		$job = $jobs->getById($taskId);
		$metadata = $job?->settingsData?->salaryVacationRecovery;
		if ($job?->type !== JobType::PIN_REQUEST || !is_array($metadata))
		{
			return;
		}
		$type = null;
		foreach (PayrollType::cases() as $candidate)
		{
			if (strtolower($candidate->name) === ($metadata['scope']['type'] ?? null))
			{
				$type = $candidate;

				break;
			}
		}
		if ($type === null)
		{
			return;
		}
		$recovery = new SalaryVacationRecoveryService($jobs, $this->connection);
		$resolve = static fn(): Result|array => $recovery->resolveContext(
			(int)($metadata['ownerUserId'] ?? 0), $job->companyId,
			(int)($metadata['scope']['employeeId'] ?? 0), $type, allowMissingPeriod: true,
		);
		$context = $resolve();
		if ($context instanceof Result || !$this->connection->lock('hr.payroll.' . $context['operationHash'], 1))
		{
			return;
		}
		$lock = 'hr.payroll.' . $context['operationHash'];
		$transactionStarted = false;
		try
		{
			$this->connection->startTransaction();
			$transactionStarted = true;
			$context = $resolve();
			if ($context instanceof Result)
			{
				return;
			}
			$state = $recovery->recoverNotificationContext($context);
			if ($state['taskId'] !== $taskId || !in_array($state['state'], ['PIN_PENDING', 'PIN_READY'], true))
			{
				return;
			}
			$job = $jobs->getByIdForUpdate($taskId, false);
			$fresh = $recovery->stateByJob($job, $context);
			if (!in_array($fresh['state'], ['PIN_PENDING', 'PIN_READY'], true)
				|| !in_array($job->status, [JobStatus::STARTED, JobStatus::IN_PROGRESS, JobStatus::DONE], true)
				|| ($job->settingsData->salaryVacationRecovery['pinNotificationAttemptedAt'] ?? null) !== null)
			{
				return;
			}
			$value = $recovery->getPinValue($job, $context);
			$employee = null;
			foreach (Container::getHcmLinkEmployeeRepository()->getByPersonId($context['mapping']['personId']) as $candidate)
			{
				if ($candidate->id === $context['scope']['employeeId']
					&& $candidate->personId === $context['mapping']['personId']
					&& $candidate->code === $context['mapping']['employeeCode'])
				{
					$employee = $candidate;

					break;
				}
			}
			if ($employee === null || $value === null || (string)$value->value === '')
			{
				return;
			}
			$jobs->updateSalaryVacationMetadata($taskId, ['pinNotificationAttemptedAt' => time()]);
			$this->connection->commitTransaction();
			$transactionStarted = false;
			$this->deliverValidated($employee, $context['ownerUserId'], (string)$value->value, $taskId);
		}
		catch (\Throwable)
		{
			// A claimed attempt is durable; an explicit Repeat can repair uncertain delivery.
		}
		finally
		{
			if ($transactionStarted)
			{
				$this->connection->rollbackTransaction();
			}
			$this->connection->unlock($lock);
		}
	}

	/** Called after commit while the caller still owns the validated operation lock. */
	public function deliverValidated(Employee $employee, int $ownerUserId, string $pin, int $taskId): bool
	{
		$accepted = $this->notifier->send($ownerUserId, $pin, $taskId);
		Container::getHcmLinkPinService()->deliverToUser($ownerUserId, $pin, $taskId);

		return $accepted;
	}
}
