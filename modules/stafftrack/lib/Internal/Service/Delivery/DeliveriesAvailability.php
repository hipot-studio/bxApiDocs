<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;

class DeliveriesAvailability
{
	public function isAvailable(int $userId): bool
	{
		return $this->isFlagEnabled() && $this->isTariffAllowed() && $this->isIntranetUser($userId);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	public function filterAvailable(array $userIds): array
	{
		if ($userIds === [] || !$this->isFlagEnabled() || !$this->isTariffAllowed())
		{
			return [];
		}

		return $this->filterIntranetUsers($userIds);
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isDeliveriesFlagEnabled();
	}

	protected function isTariffAllowed(): bool
	{
		return (new TariffRule())->isAllowed();
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}

	/**
	 * @param list<int> $userIds
	 * @return list<int>
	 */
	protected function filterIntranetUsers(array $userIds): array
	{
		return UserService::filterIntranetUsers($userIds);
	}
}
