<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Im\V2\Entity\User\UserGuest;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Intranet\UserService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\WorkDayService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\WorkReportService;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAdmission;
use Bitrix\StaffTrack\Provider\OptionProvider;

class CheckInSettingsProvider
{
	public const ERROR_DAY_START_NOT_AVAILABLE = 'STAFFTRACK_DAY_START_NOT_AVAILABLE';

	/**
	 * The verdict of the switches of the start of the day from the office as the clients read it.
	 */
	private const DAY_START_ACCESS = [
		OfficesAccess::HIDDEN->value => 'hidden',
		OfficesAccess::TARIFF_LOCKED->value => 'tariffLocked',
		OfficesAccess::AVAILABLE->value => 'available',
	];

	private int $userId;
	private NodeSettingsService $nodeSettingsService;
	private ?DayStartAdmission $dayStartAdmission = null;

	public function __construct()
	{
		$this->userId = (int)CurrentUser::get()->getId();
		$this->nodeSettingsService = new NodeSettingsService();
	}

	public function getSettings(): array
	{
		return [
			'isCheckInEnabled' => $this->isCheckInEnabled(),
			'isTimemanAvailable' => $this->isTimemanAvailable(),
			'isTimemanIntegrationEnabled' => $this->isTimemanIntegrationEnabled(),
			'isAutoCheckInEnabledInSettings' => $this->isAutoCheckInEnabledInSettings(),
			'canChangeAutoCheckIn' => $this->canChangeAutoCheckIn(),
			'isDayStartCheckInEnabledInSettings' => $this->isDayStartCheckInEnabledInSettings(),
			'canChangeDayStartCheckIn' => $this->canChangeDayStartCheckIn(),
			...$this->getDayStartSettings(),
		];
	}

	public function isCheckInEnabled(): bool
	{
		return Feature::isCheckInEnabledBySettings();
	}

	/**
	 * Every gate of the check-in at once for the user of the current request: the portal setting, the
	 * region where geo features are allowed, the licence of the work time it hangs on, the type of the
	 * user, the modules the mobile check-in is built from and the department rollout. Entry points
	 * outside the domain ask this one question instead of assembling the gates themselves.
	 *
	 * The question is asked on every page of the portal, so the gates stand in order of price: the ones
	 * answered from options and the licence first, then the loading of the three mobile modules, and the
	 * rollout that walks the HR structure last.
	 */
	public function isCheckInAvailable(): bool
	{
		return $this->isCheckInEnabled()
			&& $this->isGeoFeaturesAvailableByRegion()
			&& $this->isTimemanAllowedByLicense()
			&& $this->isAllowedForUserType()
			&& Feature::isCheckInEnabled()
			&& Feature::isCheckInRolloutEnabled($this->userId)
		;
	}

	/**
	 * The check-in marks the working time of an employee, so a guest of a chat and an external person -
	 * extranet or collaber - are refused here and not by the interface: both clients read this very flag
	 * as the verdict on the entry point. Stands ahead of the rollout, which walks the HR structure.
	 */
	protected function isAllowedForUserType(): bool
	{
		return !$this->isGuestSession() && $this->isIntranetUser($this->userId);
	}

	protected function isIntranetUser(int $userId): bool
	{
		return UserService::isIntranetUser($userId);
	}

	/**
	 * A guest keeps an auth id of its own instead of a place in the company, so the session is asked the
	 * same way the mobile login code asks it.
	 */
	protected function isGuestSession(): bool
	{
		global $USER;

		if (!isset($USER) || !Loader::includeModule('im'))
		{
			return false;
		}

		return $USER->GetParam('EXTERNAL_AUTH_ID') === UserGuest::AUTH_ID;
	}

	public function isTimemanAvailable(): bool
	{
		return WorkDayService::isAvailable();
	}

	public function isTimemanAllowedByLicense(): bool
	{
		return WorkDayService::isAllowedByLicense();
	}

	public function isTimemanIntegrationEnabled(): bool
	{
		$option = OptionProvider::getInstance()->getOption($this->userId, Option::TIMEMAN_INTEGRATION_ENABLED);

		return ($option?->getValue() ?? 'Y') === 'Y';
	}

	public function isAutoCheckInEnabled(): bool
	{
		return $this->isCheckInEnabled() && $this->nodeSettingsService->isAutoCheckInEnabled($this->userId);
	}

	/**
	 * This is the flag the mobile client reads before it starts polling the GPS, and it caches the
	 * answer for a day. So the regional gate is applied here and not by a prefilter on the action:
	 * a filter added later would not reach the copy already cached on the device.
	 */
	public function isAutoCheckInEnabledInSettings(): bool
	{
		return $this->isGeoFeaturesAvailableByRegion() && $this->isAutoCheckInEnabledInNodeSettings();
	}

	public function isGeoFeaturesAvailableByRegion(): bool
	{
		return Feature::isGeoFeaturesAvailableByRegion();
	}

	protected function isAutoCheckInEnabledInNodeSettings(): bool
	{
		return $this->nodeSettingsService->isAutoCheckInEnabledInSettings($this->userId);
	}

	/**
	 * The answer of isAutoCheckInEnabledInSettings() for an employee other than the one making the request,
	 * by the very rules his own device polls the GPS by - the regional gate included. The form of the
	 * session user stays as it is: the permission popup, the settings modal and the mark of a postponement
	 * stand on it.
	 *
	 * Nothing in the module asks it: the plaque over the timeline of a day it was written for stands on the
	 * rule of the mark of the presence list (AutoCheckInConsentRule), which counts the departments the employee
	 * is a member of and not the ones he manages. It is kept on purpose: the facade is public, and the modules
	 * that may call it are updated apart.
	 */
	public function isAutoCheckInEnabledInSettingsFor(int $userId): bool
	{
		return
			$userId > 0
			&& $this->isGeoFeaturesAvailableByRegion()
			&& $this->isAutoCheckInEnabledInNodeSettingsFor($userId)
		;
	}

	protected function isAutoCheckInEnabledInNodeSettingsFor(int $userId): bool
	{
		return $this->nodeSettingsService->isAutoCheckInEnabledInSettings($userId);
	}

	public function canChangeAutoCheckIn(): bool
	{
		return $this->nodeSettingsService->canChangeAutoCheckIn($this->userId);
	}

	/**
	 * Switching the feature on is what the region forbids, so the gate stands on this half only. Off
	 * stays open on purpose: it lowers the geo collection, and a flag stored before the region changed
	 * would otherwise be impossible to clear - the reading side answers false, and the value left in
	 * the settings would come back to life the day the region allows geo again.
	 */
	public function enableAutoCheckIn(): void
	{
		if ($this->isGeoFeaturesAvailableByRegion() && $this->isCheckInEnabled())
		{
			$this->enableAutoCheckInInNodeSettings();
		}
	}

	public function disableAutoCheckIn(): void
	{
		if ($this->isCheckInEnabled())
		{
			$this->disableAutoCheckInInNodeSettings();
		}
	}

	protected function enableAutoCheckInInNodeSettings(): void
	{
		$this->nodeSettingsService->enableAutoCheckIn($this->userId);
	}

	protected function disableAutoCheckInInNodeSettings(): void
	{
		$this->nodeSettingsService->disableAutoCheckIn($this->userId);
	}

	/**
	 * Read by the same background contour and cached for the same day as the auto check-in flag next
	 * to it, and by both generations of the mobile client: it is what opens the location permission
	 * popup where the auto mode is off. So the regional gate is applied to the value here as well -
	 * asking for the permission for a feature the region has switched off is the same request either
	 * way it was reached.
	 */
	public function isDayStartCheckInEnabled(): bool
	{
		return
			$this->isGeoFeaturesAvailableByRegion()
			&& $this->isCheckInEnabled()
			&& $this->isDayStartCheckInEnabledInWorkDaySettings()
		;
	}

	protected function isDayStartCheckInEnabledInWorkDaySettings(): bool
	{
		return WorkDayService::isDayStartCheckInEnabled();
	}

	public function isDayStartCheckInEnabledInSettings(): bool
	{
		return WorkDayService::isDayStartCheckInEnabledInSettings();
	}

	public function canChangeDayStartCheckIn(): bool
	{
		return WorkDayService::canChangeDayStartCheckIn();
	}

	/**
	 * Same rule as for the auto mode next to it: the region gates switching on, not switching off.
	 */
	public function enableDayStartCheckIn(): void
	{
		if ($this->isGeoFeaturesAvailableByRegion() && $this->isCheckInEnabled())
		{
			$this->enableDayStartCheckInInWorkDaySettings();
		}
	}

	public function disableDayStartCheckIn(): void
	{
		if ($this->isCheckInEnabled())
		{
			$this->disableDayStartCheckInInWorkDaySettings();
		}
	}

	protected function enableDayStartCheckInInWorkDaySettings(): void
	{
		WorkDayService::enableDayStartCheckIn();
	}

	protected function disableDayStartCheckInInWorkDaySettings(): void
	{
		WorkDayService::disableDayStartCheckIn();
	}

	public function isWorkTimeToolAvailable(): bool
	{
		return WorkDayService::isWorkTimeToolAvailable();
	}

	/**
	 * Draft state of the work report, not a setting - so it stays out of getSettings(), whose
	 * composition is a contract of its own.
	 */
	public function hasReportReadyForSubmit(): bool
	{
		return WorkReportService::hasReportReadyForSubmit($this->userId);
	}

	/**
	 * Switching on is refused with a code of its own wherever the switch is not open to the user: no department to
	 * write it to, the offices or the flag hidden, the region without geo features, the tariff locked or the check-in
	 * switched off. Unlike the auto check-in the refusal is not silent: the client rolls the switch back by it.
	 */
	public function enableAutoStart(): Result
	{
		if (!$this->canChangeDayStartSettings())
		{
			return $this->refuseDayStartSetting();
		}

		$this->nodeSettingsService->enableDayAutoStart($this->userId);

		return new Result();
	}

	/**
	 * Switching off is never closed: it lowers what the employees are asked about, and a setting stored before the
	 * offices were hidden would otherwise wait to come back to life the day they return.
	 */
	public function disableAutoStart(): Result
	{
		$this->nodeSettingsService->disableDayAutoStart($this->userId);

		return new Result();
	}

	public function enableOfficeOnlyStart(): Result
	{
		if (!$this->canChangeDayStartSettings())
		{
			return $this->refuseDayStartSetting();
		}

		$this->nodeSettingsService->enableOfficeOnlyStart($this->userId);

		return new Result();
	}

	public function disableOfficeOnlyStart(): Result
	{
		$this->nodeSettingsService->disableOfficeOnlyStart($this->userId);

		return new Result();
	}

	protected function getDayStartAdmission(): DayStartAdmission
	{
		return $this->dayStartAdmission ??= new DayStartAdmission();
	}

	/**
	 * The switches of the automatic start of the work day and of the start only from an office. Both are shown by the
	 * offices of the portal and the flag of the feature: hidden without them - and then the departments are not
	 * read at all - locked by the tariff, and locked rather than hidden while the check-in is switched off, as the
	 * auto check-in next to them.
	 *
	 * @return array{
	 *     dayStartAccess: 'hidden'|'tariffLocked'|'available',
	 *     isAutoStartEnabledInSettings: bool,
	 *     canChangeAutoStart: bool,
	 *     isOfficeOnlyStartEnabledInSettings: bool,
	 *     canChangeOfficeOnlyStart: bool,
	 * }
	 */
	private function getDayStartSettings(): array
	{
		$access = $this->getDayStartAdmission()->getSettingsAccess();
		$isShown = $access !== OfficesAccess::HIDDEN;
		$canChange = $this->canChangeDayStartSettingsBy($access);

		return [
			'dayStartAccess' => self::DAY_START_ACCESS[$access->value],
			'isAutoStartEnabledInSettings' => $isShown
				&& $this->nodeSettingsService->isDayAutoStartEnabledInSettings($this->userId)
			,
			'canChangeAutoStart' => $canChange,
			'isOfficeOnlyStartEnabledInSettings' => $isShown
				&& $this->nodeSettingsService->isOfficeOnlyStartEnabledInSettings($this->userId)
			,
			'canChangeOfficeOnlyStart' => $canChange,
		];
	}

	private function canChangeDayStartSettings(): bool
	{
		return $this->canChangeDayStartSettingsBy($this->getDayStartAdmission()->getSettingsAccess());
	}

	private function canChangeDayStartSettingsBy(OfficesAccess $access): bool
	{
		return $access === OfficesAccess::AVAILABLE
			&& $this->isCheckInEnabled()
			&& $this->nodeSettingsService->canChangeDayStartSettings($this->userId)
		;
	}

	private function refuseDayStartSetting(): Result
	{
		return (new Result())->addError(
			new Error(
				'The start of the work day from the office is not available',
				self::ERROR_DAY_START_NOT_AVAILABLE,
			),
		);
	}
}
