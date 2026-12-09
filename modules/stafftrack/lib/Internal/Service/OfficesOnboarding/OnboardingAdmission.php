<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\OfficesOnboarding;

use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\IdNormalizer;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeEligibility;
use Bitrix\StaffTrack\Internal\Integration\Intranet\EmployeeStanding;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;
use Bitrix\StaffTrack\Public\Provider\CheckInTargetPortalProvider;

class OnboardingAdmission
{
	public function isPortalAdmitted(): bool
	{
		return $this->areOfficesAvailable() && $this->isTargetPortal();
	}

	public function isUserAdmitted(int $userId): bool
	{
		return $userId > 0
			&& $this->isCheckInRolloutEnabled($userId)
			&& $this->getStanding($userId) === EmployeeStanding::Eligible
		;
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	public function filterAdmittedUsers(array $userIds): array
	{
		$userIds = IdNormalizer::normalize($userIds);
		if ($userIds === [])
		{
			return [];
		}

		$eligibleIds = IdNormalizer::normalize($this->filterEligible($userIds));
		if ($eligibleIds === [])
		{
			return [];
		}

		$rolloutEnabled = $this->filterCheckInRolloutEnabled($eligibleIds);

		return array_values(array_filter(
			$eligibleIds,
			static fn (int $userId): bool => ($rolloutEnabled[$userId] ?? false) === true,
		));
	}

	protected function areOfficesAvailable(): bool
	{
		return (new OfficesAvailability())->isAvailable();
	}

	protected function isTargetPortal(): bool
	{
		return (new CheckInTargetPortalProvider())->isTargetPortal();
	}

	protected function getStanding(int $userId): EmployeeStanding
	{
		return (new EmployeeEligibility())->standingOf($userId);
	}

	protected function isCheckInRolloutEnabled(int $userId): bool
	{
		return Feature::isCheckInRolloutEnabled($userId);
	}

	/**
	 * @param int[] $userIds
	 * @return int[]
	 */
	protected function filterEligible(array $userIds): array
	{
		return (new EmployeeEligibility())->filter($userIds);
	}

	/**
	 * @param int[] $userIds
	 * @return array<int, bool>
	 */
	protected function filterCheckInRolloutEnabled(array $userIds): array
	{
		return Feature::filterCheckInRolloutEnabled($userIds);
	}
}
