<?php

namespace Bitrix\StaffTrack\Public\Provider;

use Bitrix\Main\Config;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\StaffTrack\Dictionary\Option;
use Bitrix\StaffTrack\Feature;
use Bitrix\StaffTrack\Internal\Integration\HumanResources\Service\NodeSettingsService;
use Bitrix\StaffTrack\Internal\Integration\Timeman\WorkDayService;
use Bitrix\StaffTrack\Internal\Service\Office\DayStart\DayStartAdmission;
use Bitrix\StaffTrack\Provider\OptionProvider;
use Bitrix\StaffTrack\Service\OptionService;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;
use Bitrix\StaffTrackMobile\Public\Features\PresenceListFeature;

class CheckInOnboardingProvider
{
	public const GEO_AHA_STATE_SHOWN = 'shown';
	public const GEO_AHA_STATE_PENDING = 'pending';

	private const GEO_AHA_STATES = [
		self::GEO_AHA_STATE_SHOWN,
		self::GEO_AHA_STATE_PENDING,
	];

	private const MAX_SHOWS = 4;
	private const SHOW_INTERVAL_SECONDS = 7 * 86400;

	private const ONBOARDING_OPTION_MODULE = 'stafftrack';
	private const ONBOARDING_NODE_OPTION_PREFIX = 'check_in_onboarding_node_';

	private OptionService $optionService;
	private OptionProvider $optionProvider;

	public function __construct(
		?OptionService $optionService = null,
		?OptionProvider $optionProvider = null,
	)
	{
		$this->optionService = $optionService ?? OptionService::getInstance();
		$this->optionProvider = $optionProvider ?? OptionProvider::getInstance();
	}

	public function getShouldShow(int $userId): bool
	{
		if (!Loader::includeModule('stafftrackmobile'))
		{
			return false;
		}

		if (!(new CheckInFeature())->isEnabled())
		{
			return false;
		}

		if ($this->isEnabledByUser($userId))
		{
			return false;
		}

		if (!DepartmentProvider::isHeadOrDeputyOfDepartment($userId))
		{
			return false;
		}

		if ($this->isEnabledForDepartments($userId))
		{
			return false;
		}

		if ($this->getShownCount($userId) >= self::MAX_SHOWS)
		{
			return false;
		}

		return (time() - $this->getLastShownAt($userId)) >= self::SHOW_INTERVAL_SECONDS;
	}

	public function registerShown(int $userId): void
	{
		$this->optionService->save(
			$userId,
			Option::CHECKIN_ONBOARDING_BANNER_COUNT,
			(string)($this->getShownCount($userId) + 1),
		);
		$this->optionService->save(
			$userId,
			Option::CHECKIN_ONBOARDING_BANNER_LAST_SHOWN_AT,
			(string)time(),
		);

		$this->optionProvider->invalidateCache($userId);
	}

	public function enableAll(): void
	{
		if (Feature::isGeoFeaturesAvailableByRegion())
		{
			(new CheckInSettingsProvider())->enableAutoCheckIn();

			WorkDayService::enableDayStartCheckIn();
		}

		WorkDayService::enableWorkShiftOption();

		$userId = (int)CurrentUser::get()->getId();
		if ($this->isAutoStartOfferable())
		{
			(new NodeSettingsService())->enableDayAutoStart($userId);
		}

		$this->enableByUser($userId);
		$this->enableForDepartments($userId);
	}

	/**
	 * Whether the automatic start of the work day may be offered to a head to switch on: the slide of the mobile
	 * tour, the item of the web banner, the window "New" and the onboarding that switches everything on at once. The
	 * switched off check-in withdraws the offer, though the switch of the settings stays there locked.
	 */
	public function isAutoStartOfferable(): bool
	{
		return $this->getDayStartAdmission()->isOfferable();
	}

	/**
	 * The window "New" of the mobile check-in, which offers the automatic start to a head the tour will not be shown
	 * to again: the client remembers the tour as shown, or the head switched the onboarding on already - the same
	 * mark that closes the tour of a head in {@see canShowMobileOnboardingFor}. A head the tour is still owed to gets
	 * the slide of the tour instead. The window is offered while the automatic start may be switched on and is off in
	 * a department the head manages, and once; the web banner ({@see getShouldShow}) has no part in it.
	 *
	 * The marks of the user are read first, the structure of the company last.
	 */
	public function shouldShowAutoStartPromo(int $userId, bool $tourRemembered): bool
	{
		if ($userId <= 0 || $this->isAutoStartPromoShown($userId))
		{
			return false;
		}

		if (!$tourRemembered && !$this->isEnabledByUser($userId))
		{
			return false;
		}

		if (!$this->isAutoStartOfferable())
		{
			return false;
		}

		if (!DepartmentProvider::isHeadOrDeputyOfDepartment($userId))
		{
			return false;
		}

		return !(new NodeSettingsService())->isDayAutoStartEnabledInSettings($userId);
	}

	/**
	 * Remembers that the window "New" was shown, in the options of the user: once per person, not per device.
	 */
	public function markAutoStartPromoShown(int $userId): void
	{
		$this->optionService->save($userId, Option::AUTO_START_PROMO_SHOWN, 'Y');
		$this->optionProvider->invalidateCache($userId);
	}

	protected function getDayStartAdmission(): DayStartAdmission
	{
		return new DayStartAdmission();
	}

	private function isAutoStartPromoShown(int $userId): bool
	{
		return $this->getOptionValue($userId, Option::AUTO_START_PROMO_SHOWN) === 'Y';
	}

	private function isEnabledByUser(int $userId): bool
	{
		return $this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_ENABLED) === 'Y';
	}

	private function enableByUser(int $userId): void
	{
		$this->optionService->save($userId, Option::CHECKIN_ONBOARDING_ENABLED, 'Y');
		$this->optionProvider->invalidateCache($userId);
	}

	private function isEnabledForDepartments(int $userId): bool
	{
		$nodeIds = DepartmentProvider::getManagedDepartmentIds($userId);
		if ($nodeIds === [])
		{
			return false;
		}

		foreach ($nodeIds as $nodeId)
		{
			if (\Bitrix\Main\Config\Option::get(self::ONBOARDING_OPTION_MODULE, self::ONBOARDING_NODE_OPTION_PREFIX . $nodeId, 'N') !== 'Y')
			{
				return false;
			}
		}

		return true;
	}

	private function enableForDepartments(int $userId): void
	{
		$nodeIds = DepartmentProvider::getManagedDepartmentIds($userId);
		if ($nodeIds === [])
		{
			return;
		}

		foreach ($nodeIds as $nodeId)
		{
			$key = self::ONBOARDING_NODE_OPTION_PREFIX . $nodeId;
			if (\Bitrix\Main\Config\Option::get(self::ONBOARDING_OPTION_MODULE, $key, 'N') !== 'Y')
			{
				\Bitrix\Main\Config\Option::set(self::ONBOARDING_OPTION_MODULE, $key, 'Y');
			}
		}
	}

	private function getShownCount(int $userId): int
	{
		return (int)($this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_BANNER_COUNT) ?? 0);
	}

	private function getLastShownAt(int $userId): int
	{
		return (int)($this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_BANNER_LAST_SHOWN_AT) ?? 0);
	}

	private function getOptionValue(int $userId, Option $option): ?string
	{
		return $this->optionProvider->getOption($userId, $option)?->getValue();
	}

	public function isEmployeeOnboardingShown(int $userId): bool
	{
		return $this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_EMPLOYEE_SHOWN) === 'Y';
	}

	public function markEmployeeOnboardingShown(int $userId): void
	{
		$this->optionService->save(
			$userId,
			Option::CHECKIN_ONBOARDING_EMPLOYEE_SHOWN,
			'Y',
		);

		$this->optionProvider->invalidateCache($userId);
	}

	public function getEmployeeAhaResumeIndex(int $userId): int
	{
		return (int)($this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_EMPLOYEE_AHA_RESUME) ?? 0);
	}

	public function setEmployeeAhaResumeIndex(int $userId, int $index): void
	{
		$this->optionService->save(
			$userId,
			Option::CHECKIN_ONBOARDING_EMPLOYEE_AHA_RESUME,
			(string)$index,
		);

		$this->optionProvider->invalidateCache($userId);
	}

	public function getEmployeeGeoAhaState(int $userId): ?string
	{
		$state = $this->getOptionValue($userId, Option::CHECKIN_ONBOARDING_EMPLOYEE_GEO_AHA_STATE);

		return in_array($state, self::GEO_AHA_STATES, true) ? $state : null;
	}

	public function setEmployeeGeoAhaState(int $userId, string $state): void
	{
		if (!in_array($state, self::GEO_AHA_STATES, true))
		{
			return;
		}

		$currentState = $this->getEmployeeGeoAhaState($userId);

		if ($currentState === $state || $currentState === self::GEO_AHA_STATE_SHOWN)
		{
			return;
		}

		$this->optionService->save(
			$userId,
			Option::CHECKIN_ONBOARDING_EMPLOYEE_GEO_AHA_STATE,
			$state,
		);

		$this->optionProvider->invalidateCache($userId);
	}

	/**
	 * Whether the aha popup of the presence list is still owed to the user: the list is on, the popup was not
	 * shown, and the user has a team. Not the `type` of the onboarding config: a head of an empty department
	 * gets no list. The structure of the company is read last as the only costly check.
	 *
	 * @param int $userId
	 * @return bool
	 */
	public function shouldShowPresenceAha(int $userId): bool
	{
		if ($userId <= 0)
		{
			return false;
		}

		if (!$this->isPresenceListEnabled())
		{
			return false;
		}

		if ($this->isPresenceAhaShown($userId))
		{
			return false;
		}

		return $this->readSubordinateIds($userId) !== [];
	}

	/**
	 * Remembers that the popup has been shown, in the options of the user: once per person, not per device.
	 *
	 * @param int $userId
	 * @return void
	 */
	public function markPresenceAhaShown(int $userId): void
	{
		$this->optionService->save(
			$userId,
			Option::CHECKIN_PRESENCE_AHA_SHOWN,
			'Y',
		);

		$this->optionProvider->invalidateCache($userId);
	}

	/**
	 * The rollout switch of the widget; without stafftrackmobile there is no widget.
	 */
	protected function isPresenceListEnabled(): bool
	{
		if (!Loader::includeModule('stafftrackmobile'))
		{
			return false;
		}

		return Config\Feature::isEnabled(PresenceListFeature::class);
	}

	/**
	 * @param int $userId
	 * @return int[]
	 */
	protected function readSubordinateIds(int $userId): array
	{
		return DepartmentProvider::getTeamIds($userId);
	}

	private function isPresenceAhaShown(int $userId): bool
	{
		return $this->getOptionValue($userId, Option::CHECKIN_PRESENCE_AHA_SHOWN) === 'Y';
	}

	public function canShowMobileOnboardingFor(int $userId): bool
	{
		if (DepartmentProvider::isHeadOrDeputyOfDepartment($userId))
		{
			return !$this->isEnabledByUser($userId);
		}

		if ($this->isEmployeeOnboardingShown($userId))
		{
			return false;
		}

		if (!WorkDayService::isDayStartCheckInEnabled($userId))
		{
			return false;
		}

		return (new NodeSettingsService())->isAutoCheckInEnabled($userId);
	}

	/**
	 * Tells whether auto check-in is already enabled in every node the user manages.
	 *
	 * @param int $userId
	 * @return bool
	 */
	public function isCheckInEnabledForHierarchy(int $userId): bool
	{
		if ($userId <= 0 || !Feature::isGeoFeaturesAvailableByRegion())
		{
			return false;
		}

		if (!DepartmentProvider::isHeadOrDeputyOfDepartment($userId))
		{
			return false;
		}

		return (new NodeSettingsService())->isAutoCheckInEnabledInSettings($userId);
	}
}
