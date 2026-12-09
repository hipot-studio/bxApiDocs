<?php

namespace Bitrix\StaffTrack\Access;

use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeStanding;
use Bitrix\StaffTrack\Internal\Repository\OfficeRepository;
use Bitrix\StaffTrack\Trait\Singleton;

/**
 * The right to manage an office: the circle of custody manages every office, and the office manager of
 * an office manages that one while he is an active employee of the intranet. The office zero - an
 * office not yet created - is the circle's alone.
 *
 * The circle and the eligibility are remembered per user for the request, as OfficeCustody does, so ask
 * within one HTTP request only. The office manager of an office is never remembered: a caller holding
 * the row hands it in, otherwise it is read anew, so a right asked after a write sees the write.
 */
class OfficeStewardship
{
	use Singleton;

	/** @var array<int, bool> */
	private array $isEligibleCache = [];

	private ?OfficeRepository $officeRepository = null;
	private ?EmployeeEligibility $employeeEligibility = null;

	/**
	 * @param int|null $officeManagerId the office manager of the row the caller holds, 0 for none;
	 * null reads it from the office
	 */
	public function canManage(int $userId, int $officeId, ?int $officeManagerId = null): bool
	{
		return $this->getOfficeCustody()->isMember($userId)
			|| $this->isManagerOf($userId, $officeId, $officeManagerId)
		;
	}

	/**
	 * @param int|null $officeManagerId the office manager of the row the caller holds, 0 for none;
	 * null reads it from the office
	 */
	public function isManagerOf(int $userId, int $officeId, ?int $officeManagerId = null): bool
	{
		if ($userId <= 0 || $officeId <= 0)
		{
			return false;
		}

		$officeManagerId ??= $this->getOfficeRepository()->findOfficeManagerId($officeId);

		return $officeManagerId === $userId && $this->isEligible($userId);
	}

	/**
	 * @return int[] the offices the person manages as their office manager, ascending; the circle aside
	 */
	public function getManagedOfficeIds(int $userId): array
	{
		$officeIds = $this->getOfficeRepository()->getIdsByOfficeManagerId($userId);
		if ($officeIds === [] || !$this->isEligible($userId))
		{
			return [];
		}

		return $officeIds;
	}

	public function isEligible(int $userId): bool
	{
		return $this->isEligibleCache[$userId] ??=
			$this->getEmployeeEligibility()->standingOf($userId) === EmployeeStanding::Eligible
		;
	}

	protected function getOfficeCustody(): OfficeCustody
	{
		return OfficeCustody::getInstance();
	}

	protected function getOfficeRepository(): OfficeRepository
	{
		return $this->officeRepository ??= new OfficeRepository();
	}

	protected function getEmployeeEligibility(): EmployeeEligibility
	{
		return $this->employeeEligibility ??= new EmployeeEligibility();
	}
}
