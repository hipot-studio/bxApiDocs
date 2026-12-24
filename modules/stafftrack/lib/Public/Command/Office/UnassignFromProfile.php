<?php

namespace Bitrix\StaffTrack\Public\Command\Office;

use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficeEmployeeErrorCode;
use Bitrix\StaffTrack\Internal\Repository\OfficeEmployeeRepository;
use Bitrix\StaffTrack\Internal\Service\Office\ProfileAssignmentPolicy;

class UnassignFromProfile extends AbstractCommand
{
	protected OfficeEmployeeRepository $officeEmployeeRepository;
	private ?ProfileAssignmentPolicy $profileAssignmentPolicy = null;

	protected function init(): void
	{
		parent::init();

		$this->officeEmployeeRepository = new OfficeEmployeeRepository();
	}

	public function execute(OfficeDto $officeDto, int $employeeId = 0): Result
	{
		$result = new Result();
		$officeId = (int)$officeDto->id;

		if (!$this->getProfileAssignmentPolicy()->canUnassignFrom($this->userId, $employeeId, $officeId))
		{
			return $result->addError($this->getAccessDeniedError());
		}

		$currentOfficeIds = $this->officeEmployeeRepository->getOfficeIdsByUserIds([$employeeId]);
		if ((int)($currentOfficeIds[$employeeId] ?? 0) !== $officeId)
		{
			return $result->setData(['unassigned' => false]);
		}

		$deleteResult = $this->officeEmployeeRepository->deleteByOfficeIdAndUserIds($officeId, [$employeeId]);
		if (!$deleteResult->isSuccess())
		{
			$this->logFailure(__FUNCTION__, implode('; ', $deleteResult->getErrorMessages()));

			return $result->addError($this->getSaveFailedError());
		}

		return $result->setData(['unassigned' => true]);
	}

	protected function getProfileAssignmentPolicy(): ProfileAssignmentPolicy
	{
		return $this->profileAssignmentPolicy ??= new ProfileAssignmentPolicy();
	}

	protected function getSaveFailedError(): Error
	{
		return new Error('Failed to unassign the employee from the office', OfficeEmployeeErrorCode::SAVE_FAILED);
	}
}
