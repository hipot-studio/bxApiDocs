<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider\Delivery;

use Bitrix\Main\Config\Feature;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Service\Delivery\TariffRule;
use Bitrix\StaffTrack\Public\Feature\DeliveriesFlag;

class DeliveriesAvailabilityProvider
{
	public function isAvailable(int $userId): bool
	{
		return $this->isFlagEnabled() && $this->isTariffAllowed() && $this->isIntranetUser($userId);
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isEnabled(DeliveriesFlag::class);
	}

	protected function isTariffAllowed(): bool
	{
		return (new TariffRule())->isAllowed();
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}
}
