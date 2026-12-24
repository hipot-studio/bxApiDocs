<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Service\Office\DayStart;

use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\Timeman\DayAutoStartService;
use Bitrix\StaffTrack\Internal\Service\Office\OfficesAvailability;
use Bitrix\StaffTrack\Internal\Service\Office\PresenceService;

/**
 * Whether the start of the work day from the office - the automatic start by the zone of the own office and the ban
 * of the start outside the offices of the portal - exists on the portal and works for an employee. The flag of the
 * feature stands first; the offices are asked only through {@see OfficesAvailability}, the one question the module
 * asks about them.
 *
 * Two answers are given and they differ on purpose. The settings of the departments follow the offices without the
 * switch of the check-in: a switched off check-in locks the switches instead of hiding them, as it locks the auto
 * check-in next to them. The offer to switch the automatic start on needs the offices as they work right now, the
 * check-in included; the work needs them too, and the work time tracking that knows how to start the day by itself:
 * the modules are updated apart, and the one before it neither starts a day on its own nor asks anybody before a
 * start.
 */
class DayStartAdmission
{
	public function __construct(
		private readonly ?OfficesAvailability $officesAvailability = null,
		private readonly ?PresenceService $presenceService = null,
	)
	{
	}

	/**
	 * The verdict the settings of the departments are shown by: hidden without the flag of the feature, the flag of
	 * the offices or the region of geo features, a lock of the tariff as the offices have it, and the switch of the
	 * check-in left out.
	 */
	public function getSettingsAccess(): OfficesAccess
	{
		if (!$this->isFlagEnabled())
		{
			return OfficesAccess::HIDDEN;
		}

		return $this->getOfficesAvailability()->getAccessIgnoringCheckInSwitch();
	}

	/**
	 * Whether the automatic start may be offered to a head to switch on: the slide of the mobile tour, the item of
	 * the web banner, the window "New" and the onboarding that switches everything on at once. Unlike the settings,
	 * the offer goes away with the check-in: switched on then, the automatic start would do nothing (AC-015).
	 */
	public function isOfferable(): bool
	{
		return $this->isFlagEnabled()
			&& $this->getOfficesAvailability()->getAccess() === OfficesAccess::AVAILABLE
		;
	}

	/**
	 * Whether the start of the day from the office works on the portal: the flag, the offices working at the moment
	 * - the check-in, the region and the tariff with them - and the work time tracking of the automatic start.
	 */
	public function isPortalAdmitted(): bool
	{
		return $this->isFlagEnabled()
			&& $this->getOfficesAvailability()->getAccess() === OfficesAccess::AVAILABLE
			&& $this->isTimemanApiAvailable()
		;
	}

	/**
	 * The automatic start stands on the location collected from the computer, so the employee has to pass the gates
	 * of the web presence as well; they cost a query and are asked last.
	 */
	public function isAutoStartAdmitted(int $userId): bool
	{
		return $this->isPortalAdmitted() && $this->getPresenceService()->isWebSignalAllowed($userId);
	}

	protected function isFlagEnabled(): bool
	{
		return Feature::isOfficeDayStartFlagEnabled();
	}

	protected function isTimemanApiAvailable(): bool
	{
		return (new DayAutoStartService())->isApiAvailable();
	}

	private function getOfficesAvailability(): OfficesAvailability
	{
		return $this->officesAvailability ?? new OfficesAvailability();
	}

	private function getPresenceService(): PresenceService
	{
		return $this->presenceService ?? new PresenceService();
	}
}
