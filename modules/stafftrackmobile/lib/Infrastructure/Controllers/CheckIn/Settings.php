<?php

declare(strict_types=1);

namespace Bitrix\StaffTrackMobile\Infrastructure\Controllers\CheckIn;

use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\CloseSession;
use Bitrix\Main\Engine\ActionFilter\Attribute\Rule\ContentType;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Public\Provider\CheckInGeoPermissionProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInSettingsProvider;
use Bitrix\StaffTrack\Public\Provider\OfficePresenceProvider;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\Attribute\CheckInToolEnabled;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\Attribute\IntranetOnly;
use Bitrix\StaffTrackMobile\Infrastructure\ActionFilters\Attribute\NewCheckInEnabled;
use Bitrix\StaffTrackMobile\Infrastructure\Controllers\Base;

final class Settings extends Base
{
	public const ERROR_DAY_START_UNSUPPORTED = 'STAFFTRACKMOBILE_DAY_START_UNSUPPORTED';

	private const EXECUTOR_OPTIONS_CATEGORY = 'stafftrackmobile';
	private const SHOW_VISIT_MARKERS_OPTION = 'show_visit_markers';
	private const EXECUTOR_TOUR_SEEN_OPTION = 'executor_tour_seen';

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.getSettings
	 * @return array
	 */
	#[CloseSession]
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function getSettingsAction(): array
	{
		$settings = (new CheckInSettingsProvider())->getSettings();
		if (!Deliveries::isSupported())
		{
			return $settings;
		}

		$userId = (int)$this->getCurrentUser()?->getId();
		$available = Deliveries::isAvailableFor($userId);
		$settings['executorDeliveries'] = [
			'available' => $available,
			'showVisitMarkers' => $available
				&& (bool)\CUserOptions::GetOption(
					self::EXECUTOR_OPTIONS_CATEGORY,
					self::SHOW_VISIT_MARKERS_OPTION,
					true,
					$userId,
				),
			'executorTourSeen' => $available
				&& (bool)\CUserOptions::GetOption(
					self::EXECUTOR_OPTIONS_CATEGORY,
					self::EXECUTOR_TOUR_SEEN_OPTION,
					false,
					$userId,
				),
		];

		return $settings;
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.setShowVisitMarkers
	 * @param mixed $showVisitMarkers Untyped to keep the form value `false` from coercing to true.
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	#[CheckInToolEnabled]
	#[ContentType(Deliveries::CONTENT_TYPES)]
	public function setShowVisitMarkersAction($showVisitMarkers): void
	{
		$this->setExecutorOption(self::SHOW_VISIT_MARKERS_OPTION, $showVisitMarkers);
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.setExecutorTourSeen
	 * @param mixed $executorTourSeen Untyped to keep the form value `false` from coercing to true.
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	#[CheckInToolEnabled]
	#[ContentType(Deliveries::CONTENT_TYPES)]
	public function setExecutorTourSeenAction($executorTourSeen): void
	{
		$this->setExecutorOption(self::EXECUTOR_TOUR_SEEN_OPTION, $executorTourSeen);
	}

	private function setExecutorOption(string $option, mixed $value): void
	{
		$userId = (int)$this->getCurrentUser()?->getId();
		if (!Deliveries::isAvailableFor($userId))
		{
			$this->addError(new Error('Deliveries are unavailable', Deliveries::ERROR_UNAVAILABLE));

			return;
		}

		$enabled = match ($value)
		{
			true, 1, '1', 'true', 'Y' => true,
			false, 0, '0', 'false', 'N' => false,
			default => null,
		};
		if ($enabled === null)
		{
			$this->addError(new Error('Invalid executor setting', 'STAFFTRACK_EXECUTOR_SETTING_INVALID'));

			return;
		}

		if (!\CUserOptions::SetOption(self::EXECUTOR_OPTIONS_CATEGORY, $option, $enabled, false, $userId))
		{
			$this->addError(new Error('Could not save executor setting', 'STAFFTRACK_EXECUTOR_SETTING_WRITE_FAILED'));
		}
	}

	/**
	 * The background contour of the client reads this state (and caches it for a day) to decide
	 * whether to ask for the location permission and to start tracking, so it carries the regional
	 * availability of geo features as well, and whether the employee may confirm their presence in the
	 * office by a signal - a client without that permission makes no such call at all.
	 *
	 * It also carries the decision whether the popup may still be shown to the employee of the request:
	 * after enough postponements in a row it stops asking. The decision is taken by the permission
	 * facade, so the client knows neither the threshold nor the count, and a server that does not send
	 * the key is read by the client as one with no limit.
	 *
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.getLocationPermissionPopupState
	 * @return array{isAutoCheckInEnabledInSettings: bool, isCheckInRequiredOnWorkDayStart: bool, isCheckInRolloutEnabled: bool, isGeoFeaturesAvailableByRegion: bool, isPostponementLimitReached: bool, isPresenceSignalEnabled: bool}
	 */
	#[CloseSession]
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function getLocationPermissionPopupStateAction(): array
	{
		$checkInSettingsProvider = new CheckInSettingsProvider();
		$userId = (int)$this->getCurrentUser()?->getId();

		return [
			'isAutoCheckInEnabledInSettings' => $checkInSettingsProvider->isAutoCheckInEnabledInSettings(),
			'isCheckInRequiredOnWorkDayStart' => $checkInSettingsProvider->isDayStartCheckInEnabled(),
			'isCheckInRolloutEnabled' => Feature::isCheckInRolloutEnabled($userId),
			'isGeoFeaturesAvailableByRegion' => $checkInSettingsProvider->isGeoFeaturesAvailableByRegion(),
			'isPostponementLimitReached' => $this->isPostponementLimitReached($userId),
			'isPresenceSignalEnabled' => (new OfficePresenceProvider())->isSignalAllowed($userId),
		];
	}

	/**
	 * Called when the employee leaves the popup without the permission, by the button as well as by
	 * the swipe. The action takes no parameter: which scenarios the mark names is decided by the
	 * server, because the state above is cached by the client for a day.
	 *
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.postponeLocationPermission
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function postponeLocationPermissionAction(): void
	{
		(new CheckInGeoPermissionProvider())->registerPostponed((int)$this->getCurrentUser()?->getId());
	}

	/**
	 * Called when the permission is actually granted. The client is what tells the server about it:
	 * the consent itself is kept on the device, and a granted permission of the phone leaves no trace
	 * the server could read on its own. Repeating the call changes nothing.
	 *
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.registerLocationPermissionGranted
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function registerLocationPermissionGrantedAction(): void
	{
		(new CheckInGeoPermissionProvider())->registerGranted((int)$this->getCurrentUser()?->getId());
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.enableAutoCheckIn
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function enableAutoCheckInAction(): void
	{
		(new CheckInSettingsProvider())->enableAutoCheckIn();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.disableAutoCheckIn
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function disableAutoCheckInAction(): void
	{
		(new CheckInSettingsProvider())->disableAutoCheckIn();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.enableDayStartCheckIn
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function enableDayStartCheckInAction(): void
	{
		(new CheckInSettingsProvider())->enableDayStartCheckIn();
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.disableDayStartCheckIn
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function disableDayStartCheckInAction(): void
	{
		(new CheckInSettingsProvider())->disableDayStartCheckIn();
	}

	/**
	 * The switches of the start of the work day from the office. Unlike the auto check-in a refusal of the provider
	 * comes back to the client as an error with the code of the provider: the client rolls the switch back by it.
	 *
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.enableAutoStart
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function enableAutoStartAction(): void
	{
		$this->changeDayStartSetting(
			static fn (CheckInSettingsProvider $provider): Result => $provider->enableAutoStart(),
		);
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.disableAutoStart
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function disableAutoStartAction(): void
	{
		$this->changeDayStartSetting(
			static fn (CheckInSettingsProvider $provider): Result => $provider->disableAutoStart(),
		);
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.enableOfficeOnlyStart
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function enableOfficeOnlyStartAction(): void
	{
		$this->changeDayStartSetting(
			static fn (CheckInSettingsProvider $provider): Result => $provider->enableOfficeOnlyStart(),
		);
	}

	/**
	 * @ajaxAction stafftrackmobile.v2.CheckIn.Settings.disableOfficeOnlyStart
	 */
	#[IntranetOnly]
	#[NewCheckInEnabled]
	public function disableOfficeOnlyStartAction(): void
	{
		$this->changeDayStartSetting(
			static fn (CheckInSettingsProvider $provider): Result => $provider->disableOfficeOnlyStart(),
		);
	}

	/**
	 * stafftrack and stafftrackmobile are updated independently, and a stafftrack build without the settings of the
	 * start of the day from the office refuses every switch with a code of its own: the client rolls it back as after
	 * any refusal. The four switches came in one build, so one of them stands for all.
	 *
	 * @param \Closure(CheckInSettingsProvider): Result $change
	 */
	private function changeDayStartSetting(\Closure $change): void
	{
		// @phpstan-ignore function.alreadyNarrowedType (the stafftrack of the portal may predate the method)
		if (!method_exists(CheckInSettingsProvider::class, 'enableAutoStart'))
		{
			$this->addError(new Error(
				'The settings of the start of the work day are not supported',
				self::ERROR_DAY_START_UNSUPPORTED,
			));

			return;
		}

		$this->addErrors($change(new CheckInSettingsProvider())->getErrors());
	}

	/**
	 * stafftrack and stafftrackmobile are updated independently, and the popup state is what the background
	 * of the check-in on the device starts by: an error there leaves it without the state, and without the
	 * state it starts nothing - no auto check-in, no onboarding, no popup - and keeps asking. So a stafftrack
	 * build without the decision is read as one with no limit, the same way the client reads a server that
	 * does not send the key.
	 */
	private function isPostponementLimitReached(int $userId): bool
	{
		// @phpstan-ignore function.alreadyNarrowedType (the stafftrack of the portal may predate the method)
		if (!method_exists(CheckInGeoPermissionProvider::class, 'isPostponementLimitReached'))
		{
			return false;
		}

		return (new CheckInGeoPermissionProvider())->isPostponementLimitReached($userId);
	}
}
