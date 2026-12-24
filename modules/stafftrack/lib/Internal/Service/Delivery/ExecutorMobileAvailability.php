<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Delivery;

use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\StaffTrackMobile\CheckInFeatureAccess;

class ExecutorMobileAvailability
{
	public function isAvailable(int $actorId): bool
	{
		return $this->isPortalAvailable()
			&& $this->isDeliveriesAvailable($actorId)
			&& $this->isMobileDeliveriesFlagEnabled($actorId);
	}

	/**
	 * @param list<int> $actorIds
	 * @return list<int>
	 */
	public function filterAvailable(array $actorIds): array
	{
		if ($actorIds === [] || !$this->isPortalAvailable())
		{
			return [];
		}

		return array_values(array_filter(
			$this->filterDeliveriesAvailable($actorIds),
			$this->isMobileDeliveriesFlagEnabled(...),
		));
	}

	public function isPortalAvailable(): bool
	{
		return $this->hasMobileCheckInFeature()
			&& $this->isCheckInEnabled()
			&& $this->isCheckInToolEnabled()
			&& $this->isGeoFeaturesAvailableByRegion();
	}

	protected function isMobileDeliveriesFlagEnabled(int $actorId): bool
	{
		return Feature::isMobileDeliveriesFlagEnabled($actorId);
	}

	protected function hasMobileCheckInFeature(): bool
	{
		return CheckInFeatureAccess::isAvailable();
	}

	protected function isCheckInEnabled(): bool
	{
		return CheckInFeatureAccess::isEnabled();
	}

	protected function isCheckInToolEnabled(): bool
	{
		return Feature::isCheckInEnabledBySettings();
	}

	protected function isDeliveriesAvailable(int $actorId): bool
	{
		return (new DeliveriesAvailability())->isAvailable($actorId);
	}

	/**
	 * @param list<int> $actorIds
	 * @return list<int>
	 */
	protected function filterDeliveriesAvailable(array $actorIds): array
	{
		return (new DeliveriesAvailability())->filterAvailable($actorIds);
	}

	protected function isGeoFeaturesAvailableByRegion(): bool
	{
		return Feature::isGeoFeaturesAvailableByRegion();
	}
}
