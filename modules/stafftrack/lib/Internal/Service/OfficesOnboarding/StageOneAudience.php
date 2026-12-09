<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\StaffTrack\Access\Model\OfficeModel;
use Bitrix\StaffTrack\Access\Model\UserModel;
use Bitrix\StaffTrack\Access\OfficeAccessController;
use Bitrix\StaffTrack\Access\OfficeAction;
use Bitrix\StaffTrack\Integration\HumanResources\DepartmentAccess;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\DepartmentProvider;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;

class StageOneAudience
{
	private OnboardingAdmission $admission;

	public function __construct(?OnboardingAdmission $admission = null)
	{
		$this->admission = $admission ?? new OnboardingAdmission();
	}

	/**
	 * @return int[]
	 */
	public function getRecipientIds(): array
	{
		$recipientIds = $this->admission->filterAdmittedUsers(IdNormalizer::normalize($this->getAdminIds()));
		sort($recipientIds);

		return $recipientIds;
	}

	public function isAddressee(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		return ($this->isAdmin($userId) || $this->isHeadOrDeputyOfDepartment($userId))
			&& $this->canAddOffice($userId)
		;
	}

	/**
	 * @return int[]
	 */
	protected function getAdminIds(): array
	{
		return DepartmentProvider::getAdminIds();
	}

	protected function isAdmin(int $userId): bool
	{
		return UserModel::createFromId($userId)->isAdmin();
	}

	protected function isHeadOrDeputyOfDepartment(int $userId): bool
	{
		return DepartmentAccess::getInstance()->isHeadOrDeputyOfDepartment($userId);
	}

	protected function canAddOffice(int $userId): bool
	{
		return OfficeAccessController::getInstance($userId)
			->check(OfficeAction::ADD, OfficeModel::createFromId(0))
		;
	}
}
