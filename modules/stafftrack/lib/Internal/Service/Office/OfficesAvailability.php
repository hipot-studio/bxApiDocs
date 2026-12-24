<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office;

use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Feature;

/**
 * Whether the office directory is switched on at all. Three conditions answer it and every entrance to
 * the directory asks the same three in the same order: the ajax surface through its prefilter, the
 * uploader of the photos, the access model of the photo storage and the public page of the offices.
 *
 * The answer is computed here rather than in the public provider above it, because the entrances of the
 * disk live in the private zone of the module and may not reach the public one.
 *
 * What the three conditions are read from is not sealed: the protected methods below are the seams a
 * test replaces - neither the settings of the portal nor the region of the license is reachable from a
 * unit test.
 */
class OfficesAvailability
{
	public function getAccess(): OfficesAccess
	{
		if (!$this->isCheckInEnabled())
		{
			return OfficesAccess::HIDDEN;
		}

		return $this->getAccessIgnoringCheckInSwitch();
	}

	/**
	 * The same verdict with the switch of the check-in left out, and nothing else: the flag of the offices, the
	 * region and the tariff are asked in the same order. It is for a surface that locks itself while the check-in is
	 * switched off rather than disappearing - the settings of the start of the day from the office - and it is not an
	 * answer to whether the offices work: that is {@see getAccess()} alone.
	 */
	public function getAccessIgnoringCheckInSwitch(): OfficesAccess
	{
		$isVisible = $this->isOfficesFlagEnabled()
			&& $this->isGeoFeaturesAvailableByRegion()
		;
		if (!$isVisible)
		{
			return OfficesAccess::HIDDEN;
		}

		if (!$this->isAllowedByTariff())
		{
			return OfficesAccess::TARIFF_LOCKED;
		}

		return OfficesAccess::AVAILABLE;
	}

	public function isAvailable(): bool
	{
		return $this->getAccess() === OfficesAccess::AVAILABLE;
	}

	public function isVisible(): bool
	{
		return $this->getAccess() !== OfficesAccess::HIDDEN;
	}

	public function isTariffLocked(): bool
	{
		return $this->getAccess() === OfficesAccess::TARIFF_LOCKED;
	}

	protected function isCheckInEnabled(): bool
	{
		return Feature::isCheckInEnabledBySettings();
	}

	protected function isOfficesFlagEnabled(): bool
	{
		return Feature::isOfficesFlagEnabled();
	}

	protected function isGeoFeaturesAvailableByRegion(): bool
	{
		return Feature::isGeoFeaturesAvailableByRegion();
	}

	protected function isAllowedByTariff(): bool
	{
		return (new OfficesTariffRule())->isAllowed();
	}
}
