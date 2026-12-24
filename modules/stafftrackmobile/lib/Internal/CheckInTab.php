<?php

namespace Bitrix\StaffTrackMobile\Internal;

use Bitrix\Main\Config\Feature as CoreFeature;
use Bitrix\Main\Loader;
use Bitrix\Main\LoaderException;
use Bitrix\Main\Localization\Loc;
use Bitrix\Mobile\Config\Feature;
use Bitrix\Mobile\Config\FeatureFlag;
use Bitrix\Mobile\Context;
use Bitrix\Mobile\Tab\Tabable;
use Bitrix\Mobile\Tab\Utils;
use Bitrix\MobileApp\Janative\Manager;
use Bitrix\Intranet\User as IntranetUser;
use Bitrix\StaffTrack\Dictionary\OfficesAccess;
use Bitrix\StaffTrack\Feature as StaffTrackFeature;
use Bitrix\StaffTrack\Public\Provider\CheckInSettingsProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;
use Bitrix\StaffTrackMobile\Internal\WorkReport\WorkReportCounter;
use Bitrix\StaffTrackMobile\Public\Features\CheckInFeature;
use Bitrix\StaffTrackMobile\Public\Features\OfficesTabFlag;
use Bitrix\TimemanMobile\Public\Features\WorkReportsFeature;
use Bitrix\Main\Config\Option;

class CheckInTab implements Tabable
{
	private const OFFICES_ACCESS_TARIFF_LOCKED = 'tariff_locked';
	private const OFFICES_ACCESS_HIDDEN = 'hidden';

	private Context $context;
	private ?array $tabItems = null;
	private ?array $timemanDependentTabs = null;
	private ?bool $isTimemanAvailable = null;
	private ?bool $isGeoFeaturesAvailableByRegion = null;
	private ?CheckInSettingsProvider $settingsProvider = null;
	private ?WorkReportCounter $workReportCounter = null;

	public static function onBeforeTabsGet(): array
	{
		return [
			[
				'code' => 'check_in',
				'class' => static::class,
			],
		];
	}

	/**
	 * @throws LoaderException
	 * @throws \Exception
	 */
	public function getData(): ?array
	{
		if (!$this->isAvailable())
		{
			return null;
		}

		return $this->getDataInternal();
	}

	/**
	 * @throws \Exception
	 */
	public function getMenuData(): ?array
	{
		return [
			'id' => $this->getId(),
			'title' => $this->getTitle(),
			'imageName' => $this->getIconId(),
			'useLetterImage' => true,
			'section_code' => 'teamwork',
			'params' => [
				'id' => 'stafftrack_check_in',
				'counter' => WorkReportCounter::CODE,
				'onclick' => Utils::getComponentJSCode($this->getDataInternal()['component']),
				'analytics' => [
					'tool' => 'checkin',
					'category' => 'shift',
					'event' => 'open_section',
					'c_section' => 'ava_menu',
					'c_element' => 'tools_block',
				],
			],
			'tag' => 'new',
		];
	}

	/**
	 * @throws LoaderException
	 */
	public function isAvailable(): bool
	{
		if ($this->context->isCollaber || $this->context->extranet)
		{
			return false;
		}

		return
			Loader::includeModule('intranet')
			&& Loader::includeModule('stafftrack')
			&& Loader::includeModule('stafftrackmobile')
			&& Feature::isEnabled(CheckInFeature::class)
			&& $this->hasVisibleTabs();
	}

	/**
	 * Whether the tabs of the check-in have the offices tab for the person of the context, by the rule the
	 * tab is built under. A link to an office opens the tab for those who have it and the web card for the rest.
	 *
	 * @throws LoaderException
	 */
	public function hasOfficesTab(): bool
	{
		return $this->getOfficesTab() !== [] && $this->isAvailable();
	}

	public function getId(): string
	{
		return 'check-in';
	}

	public function getTitle(): ?string
	{
		return Loc::getMessage('STAFFTRACKMOBILE_TAB_NAME_CHECK_IN');
	}

	public function getShortTitle(): ?string
	{
		return Loc::getMessage('STAFFTRACKMOBILE_TAB_NAME_CHECK_IN');
	}

	public function shouldShowInMenu(): bool
	{
		return $this->isAvailable();
	}

	public function canBeRemoved(): bool
	{
		return true;
	}

	public function canChangeSort(): bool
	{
		return true;
	}

	public function defaultSortValue(): int
	{
		return 400;
	}

	/**
	 * @param Context $context
	 * @return void
	 */
	public function setContext($context): void
	{
		$this->context = $context;
		$this->tabItems = null;
		$this->timemanDependentTabs = null;
		$this->isTimemanAvailable = null;
		$this->isGeoFeaturesAvailableByRegion = null;
		$this->settingsProvider = null;
		$this->workReportCounter = null;
	}

	public function getIconId(): string
	{
		return 'location';
	}

	public function getSectionComponent(): ?array
	{
		if (
			!$this->isAvailable()
			|| !in_array('shifts', array_column($this->getTabItems(), 'id'), true)
		)
		{
			return null;
		}

		return $this->getTabsComponent();
	}

	private function getDataInternal(): array
	{
		return [
			'id' => 'check-in',
			'badgeCode' => 'check-in',
			'sort' => 400,
			'imageName' => $this->getIconId(),
			'component' => $this->getTabsComponent(),
		];
	}

	private function getTabsComponent(): array
	{
		$items = $this->getTabItems();

		$unavailableTabIds = $this->isTimemanAvailable()
			? []
			: array_column($this->getTimemanDependentTabs(), 'id');

		$isOfficesTariffLocked = in_array('offices', array_column($items, 'id'), true)
			&& $this->isOfficesAccess(self::OFFICES_ACCESS_TARIFF_LOCKED)
		;
		if ($isOfficesTariffLocked)
		{
			$unavailableTabIds[] = 'offices';
		}

		$componentCode = 'stafftrack.check-in-v3.tabs';
		$params = [
			'COMPONENT_CODE' => $componentCode,
			'USER_ID' => $this->context->userId,
			'SITE_ID' => $this->context->siteId,
			'UNAVAILABLE_TAB_IDS' => $unavailableTabIds,
		];
		if ($isOfficesTariffLocked)
		{
			$params['OFFICES_TARIFF_STUB'] = [
				'isCloud' => $this->isCloud(),
				'canChangeTariff' => $this->canChangeTariff(),
			];
		}

		return [
			'name' => 'JSStackComponent',
			'title' => $this->getTitle(),
			'componentCode' => $componentCode,
			'scriptPath' => Manager::getComponentPath('stafftrack:' . $componentCode),
			'rootWidget' => [
				'name' => 'tabs',
				'settings' => [
					'objectName' => 'tabs',
					'grabTitle' => false,
					'grabButtons' => true,
					'grabSearch' => true,
					'useLargeTitleMode' => true,
					'tabs' => [
						'items' => $items,
					],
				],
			],
			'params' => $params,
		];
	}

	private function getTabItems(): array
	{
		if ($this->tabItems === null)
		{
			$this->tabItems = array_merge(
				array_filter([$this->getShiftsTab(), $this->getOfficesTab()]),
				$this->getTimemanDependentTabs()
			);
		}

		return $this->tabItems;
	}

	private function hasVisibleTabs(): bool
	{
		return $this->isGeoFeaturesAvailableByRegion()
			|| $this->hasTimemanDependentTabs();
	}

	private function getTimemanDependentTabs(): array
	{
		if ($this->timemanDependentTabs === null)
		{
			$this->timemanDependentTabs = $this->hasTimemanDependentTabs()
				? array_values(array_filter([
					$this->getWorkDaysTab(),
					$this->getWorkReportsTab($this->getWorkReportCounter()->isReportReadyForLabel()),
				]))
				: [];
		}

		return $this->timemanDependentTabs;
	}

	private function hasTimemanDependentTabs(): bool
	{
		return $this->isTimemanAvailable()
			|| $this->getSettingsProvider()->isTimemanAllowedByLicense();
	}

	private function isTimemanAvailable(): bool
	{
		return $this->isTimemanAvailable ??= $this->getWorkReportCounter()->isTimemanAvailableAsTab();
	}

	private function getSettingsProvider(): CheckInSettingsProvider
	{
		return $this->settingsProvider ??= new CheckInSettingsProvider();
	}

	/**
	 * The rule the label of the work reports tab and the counter of the item share.
	 */
	protected function getWorkReportCounter(): WorkReportCounter
	{
		return $this->workReportCounter ??= new WorkReportCounter();
	}

	private function getShiftsTab(): array
	{
		if (!$this->isGeoFeaturesAvailableByRegion())
		{
			return [];
		}

		return [
			'id' => 'shifts',
			'title' => Loc::getMessage('STAFFTRACKMOBILE_TAB_NAVIGATION_TAB_SHIFTS'),
			'spotlightId' => 'stafftrack-aha-shifts-tab',
			'disableScroll' => true,
			'widget' => [
				'name' => 'layout',
				'code' => 'shifts',
				'settings' => [
					'objectName' => 'layout',
				],
			],
		];
	}

	private function getOfficesTab(): array
	{
		if (
			!$this->isOfficesTabFlagEnabled()
			|| !$this->isGeoFeaturesAvailableByRegion()
			|| $this->isOfficesAccess(self::OFFICES_ACCESS_HIDDEN)
		)
		{
			return [];
		}

		return [
			'id' => 'offices',
			'title' => Loc::getMessage('STAFFTRACKMOBILE_TAB_NAVIGATION_TAB_OFFICES'),
			'spotlightId' => 'stafftrack-aha-offices-tab',
			'disableScroll' => true,
			'widget' => [
				'name' => 'layout',
				'code' => 'offices',
				'settings' => [
					'objectName' => 'layout',
				],
			],
		];
	}

	protected function isOfficesTabFlagEnabled(): bool
	{
		return CoreFeature::isEnabled(OfficesTabFlag::class);
	}

	private function isOfficesAccess(string $access): bool
	{
		return $this->getOfficesAccess()?->value === $access;
	}

	protected function getOfficesAccess(): ?OfficesAccess
	{
		$provider = new OfficesAvailabilityProvider();
		// @phpstan-ignore function.alreadyNarrowedType (an older stafftrack has no such method)
		if (!method_exists($provider, 'getAccess'))
		{
			return null;
		}

		return $provider->getAccess();
	}

	protected function isCloud(): bool
	{
		return Loader::includeModule('bitrix24');
	}

	protected function canChangeTariff(): bool
	{
		$userId = (int)$this->context->userId;
		if ($userId <= 0 || !Loader::includeModule('intranet'))
		{
			return false;
		}

		return (new IntranetUser($userId))->isAdmin();
	}

	protected function isGeoFeaturesAvailableByRegion(): bool
	{
		return $this->isGeoFeaturesAvailableByRegion ??= StaffTrackFeature::isGeoFeaturesAvailableByRegion();
	}

	private function getWorkReportsTab(bool $hasPendingDraftReport = false): array
	{
		if (!$this->isWorkReportsOptionEnabled())
		{
			return [];
		}

		return [
			'id' => 'work-reports',
			'title' => Loc::getMessage('STAFFTRACKMOBILE_TAB_NAVIGATION_TAB_WORK_REPORTS'),
			'label' => $hasPendingDraftReport ? '1' : '',
			'spotlightId' => 'stafftrack-aha-work-reports-tab',
			'widget' => [
				'name' => 'layout',
				'code' => 'work-reports',
				'settings' => [
					'objectName' => 'layout',
				],
			],
		];
	}

	/**
	 * The option of the work reports as timemanmobile reads it; the check-in is the gate of the section in
	 * isAvailable(). A timemanmobile that does not tell the option, or none at all, leaves it read as before.
	 */
	private function isWorkReportsOptionEnabled(): bool
	{
		$flag = $this->getWorkReportsFlag();
		if ($flag !== null && is_callable([$flag, 'isOptionEnabled']))
		{
			return $flag->isOptionEnabled();
		}

		return Option::get('timemanmobile', 'work_reports_enabled', 'N') === 'Y';
	}

	protected function getWorkReportsFlag(): ?FeatureFlag
	{
		return
			Loader::includeModule('timemanmobile') && class_exists(WorkReportsFeature::class)
				? new WorkReportsFeature()
				: null
		;
	}

	private function getWorkDaysTab(): array
	{
		return [
			'id' => 'work-days',
			'title' => Loc::getMessage('STAFFTRACKMOBILE_TAB_NAVIGATION_TAB_WORK_DAYS'),
			'spotlightId' => 'stafftrack-aha-work-days-tab',
			'widget' => [
				'name' => 'layout',
				'code' => 'work-days',
				'settings' => [
					'objectName' => 'layout',
				],
			],
		];
	}
}
