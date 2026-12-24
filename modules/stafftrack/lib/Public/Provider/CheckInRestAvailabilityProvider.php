<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Public\Command\CheckIn\AbstractCommand;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;

class CheckInRestAvailabilityProvider
{
	public const CODE_UNAVAILABLE = 'STAFFTRACK_CHECK_IN_UNAVAILABLE';

	public function isAvailableToPortal(): bool
	{
		return $this->isRestFlagEnabled()
			&& $this->isNewCheckInEnabled()
			&& $this->isCheckInEnabledBySettings()
			&& $this->isGeoAvailableByRegion()
		;
	}

	public function getRefusalCode(): ?string
	{
		if (!$this->isAvailableToPortal())
		{
			return self::CODE_UNAVAILABLE;
		}

		if (!$this->isGeoEncryptionAvailable())
		{
			return AbstractCommand::ERROR_GEO_ENCRYPTION_UNAVAILABLE;
		}

		return null;
	}

	protected function isRestFlagEnabled(): bool
	{
		return Feature::isCheckInRestFlagEnabled();
	}

	protected function isNewCheckInEnabled(): bool
	{
		return Loader::includeModule('stafftrackmobile') && (new CheckInFeature())->isEnabled();
	}

	protected function isCheckInEnabledBySettings(): bool
	{
		return Feature::isCheckInEnabledBySettings();
	}

	protected function isGeoAvailableByRegion(): bool
	{
		return Feature::isGeoFeaturesAvailableByRegion();
	}

	protected function isGeoEncryptionAvailable(): bool
	{
		return Feature::isGeoEncryptionAvailable();
	}
}
