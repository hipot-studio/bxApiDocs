<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficeStaffVisibility;
use Bitrix\StaffTrack\Internal\Model\Office;
use Bitrix\StaffTrack\Internal\Service\Office\ProfileAssignmentPolicy;

class AssignFromProfile extends AbstractStaffAssignment
{
	private ?ProfileAssignmentPolicy $profileAssignmentPolicy = null;

	public function execute(OfficeDto $officeDto, int $employeeId = 0): Result
	{
		$result = new Result();
		$policy = $this->getProfileAssignmentPolicy();

		if ($policy->getScope($this->userId, $employeeId)->isEmpty())
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$officeId = $officeDto->id;
		if ($officeId <= 0)
		{
			return $result->addError($this->getNotFoundError());
		}

		if (!$this->officeRepository->lock($officeId))
		{
			$this->logFailureQuietly(__FUNCTION__, 'office ' . $officeId . ' is held by another operation');

			return $result->addError($this->getBusyError());
		}

		try
		{
			$office = $this->officeRepository->getById($officeId);
			if ($office === null)
			{
				return $result->addError(
					$policy->canAssignTo($this->userId, $employeeId, $officeId, OfficeStaffVisibility::REQUEST)
						? $this->getNotFoundError()
						: $this->getAccessDeniedError()
				);
			}

			$mode = OfficeStaffVisibility::tryFrom((string)$office->getStaffVisibility())
				?? OfficeStaffVisibility::REQUEST
			;
			if (!$policy->canAssignTo($this->userId, $employeeId, $officeId, $mode))
			{
				return $result->addError($this->getAccessDeniedError());
			}

			$currentOfficeIds = $this->officeEmployeeRepository->getOfficeIdsByUserIds([$employeeId]);
			if ((int)($currentOfficeIds[$employeeId] ?? 0) === $officeId)
			{
				return $result->setData(['assigned' => false]);
			}

			$assigned = $this->writeChunk($officeId, [$employeeId], 0)['assigned'];
		}
		catch (\Throwable $exception)
		{
			$this->logFailureQuietly(__FUNCTION__, $this->describeThrowable($exception));

			return $result->addError($this->getSaveFailedError());
		}
		finally
		{
			$this->officeRepository->unlock($officeId);
		}

		if ($assigned === 0)
		{
			return $result->addError($this->getSaveFailedError());
		}

		$this->notifyAssigned($office, $employeeId);
		$this->addBackgroundJob(fn () => $this->settleAccessRequests($officeId));

		return $result->setData(['assigned' => true]);
	}

	protected function keepMovers(array $movers, int $viewerId): array
	{
		return $movers;
	}

	protected function getProfileAssignmentPolicy(): ProfileAssignmentPolicy
	{
		return $this->profileAssignmentPolicy ??= new ProfileAssignmentPolicy();
	}

	private function notifyAssigned(Office $office, int $employeeId): void
	{
		$officeId = (int)$office->getId();
		$title = (string)$office->getTitle();

		if ($employeeId !== $this->userId)
		{
			$this->notifyStaffAssigned($officeId, $title, [$employeeId]);

			return;
		}

		$storedManagerId = $office->getOfficeManagerId();
		$officeManagerId = $storedManagerId === null ? null : (int)$storedManagerId;

		$this->addBackgroundJob(function () use ($officeId, $title, $officeManagerId, $employeeId): void {
			try
			{
				$this->officeManagerNotifier->notifySelfAssigned($officeId, $title, $officeManagerId, $employeeId);
			}
			catch (\Throwable $exception)
			{
				$this->logFailureQuietly('notifyAssigned', $this->describeThrowable($exception));
			}
		});
	}
}
