<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Infrastructure\Component\OfficesTariffStub;
use Bitrix\StaffTrack\Integration\Calendar\SettingsProvider;
use Bitrix\StaffTrack\Public\Feature\WebPresenceFlag;
use Bitrix\StaffTrack\Public\Provider\OfficeProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesMapProvider;
use Bitrix\UI\Buttons\CreateButton;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

Loc::loadMessages(__FILE__);

class StaffTrackOfficesComponent extends \CBitrixComponent
{
	private const CREATE_BUTTON_ID = 'stafftrack-offices-create-button';
	private const CREATE_OFFICE_CLICK_EVENT = 'BX.Stafftrack.Offices:onCreateOfficeClick';
	private const UNASSIGNED_COUNTER_ID = 'stafftrack-offices-unassigned-counter';
	private const SEARCH_CONTAINER_ID = 'stafftrack-offices-search';

	public function onPrepareComponentParams($arParams): array
	{
		$arParams = parent::onPrepareComponentParams($arParams);
		$arParams['FOCUS_OFFICE_ID'] = $this->preparePositiveId($arParams['FOCUS_OFFICE_ID'] ?? null);

		return $arParams;
	}

	public function executeComponent(): void
	{
		$this->arResult = $this->prepareResult();

		$this->includeComponentTemplate();
	}

	protected function prepareResult(): array
	{
		if ($this->getAvailabilityProvider()->isTariffLocked())
		{
			return [
				'PAGE_TITLE' => Loc::getMessage('STAFFTRACK_OFFICES_PAGE_TITLE'),
				'IS_TARIFF_LOCKED' => true,
				'IS_MAP_AVAILABLE' => false,
				'MAP_PARAMS' => [],
				'LOCKED_HEADER' => $this->prepareLockedHeader(),
			];
		}

		$mapProvider = $this->getMapProvider();

		$isMapAvailable = $mapProvider->isMapAvailable();
		$mapParams = [];

		if ($isMapAvailable)
		{
			$mapParams = $mapProvider->getMapParams();
			$mapParams['focusOfficeId'] = $this->arParams['FOCUS_OFFICE_ID'];
			$mapParams['searchContainerId'] = self::SEARCH_CONTAINER_ID;
			$mapParams['firstIsoWeekDay'] = $this->getFirstIsoWeekDay();

			$isToolbarAvailable = $this->isToolbarAvailable();
			$isOfficeFormAvailable = $isToolbarAvailable && $mapProvider->isPortalSourceOsm();
			$canCreateOffice = $isToolbarAvailable && $this->canCreateOffice();

			if ($isOfficeFormAvailable)
			{
				$mapParams['officeForm'] = [
					'isPhotoUploadAvailable' => $this->isPhotoUploadAvailable(),
					'isNetworkAvailable' => $this->isOfficeNetworkAvailable(),
				];

				if ($canCreateOffice)
				{
					$this->addCreateButton();
				}
			}

			if ($canCreateOffice)
			{
				$mapParams['unassignedEmployees'] = [
					'containerId' => self::UNASSIGNED_COUNTER_ID,
					'count' => $this->getUnassignedEmployeesCount(),
				];
				$this->addUnassignedEmployeesCounter();
			}
		}

		return [
			'PAGE_TITLE' => Loc::getMessage('STAFFTRACK_OFFICES_PAGE_TITLE'),
			'IS_TARIFF_LOCKED' => false,
			'IS_MAP_AVAILABLE' => $isMapAvailable,
			'MAP_PARAMS' => $mapParams,
		];
	}

	protected function getMapProvider(): OfficesMapProvider
	{
		return new OfficesMapProvider();
	}

	protected function getAvailabilityProvider(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function getOfficeProvider(): OfficeProvider
	{
		return new OfficeProvider();
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	protected function isPhotoUploadAvailable(): bool
	{
		return Loader::includeModule('disk');
	}

	protected function isOfficeNetworkAvailable(): bool
	{
		return Feature::isEnabled(WebPresenceFlag::class);
	}

	protected function getFirstIsoWeekDay(): int
	{
		return SettingsProvider::getInstance()->getFirstIsoWeekDay();
	}

	private function isToolbarAvailable(): bool
	{
		return $this->getCurrentUserId() > 0 && Loader::includeModule('ui');
	}

	private function canCreateOffice(): bool
	{
		return $this->getOfficeProvider()->canCreateOffice($this->getCurrentUserId());
	}

	private function getUnassignedEmployeesCount(): int
	{
		return $this->getOfficeProvider()->getUnassignedEmployeesCount($this->getCurrentUserId());
	}

	/**
	 * @return array{searchContainerId?: string, unassignedContainerId?: ?string}
	 */
	private function prepareLockedHeader(): array
	{
		if (!$this->isToolbarAvailable())
		{
			return [];
		}

		$header = [
			'searchContainerId' => self::SEARCH_CONTAINER_ID,
			'unassignedContainerId' => null,
		];

		if ($this->canCreateOffice())
		{
			$this->addCreateButton(true);
			$this->addUnassignedEmployeesCounter();
			$header['unassignedContainerId'] = self::UNASSIGNED_COUNTER_ID;
		}

		return $header;
	}

	private function addCreateButton(bool $isTariffLocked = false): void
	{
		$params = [
			'id' => self::CREATE_BUTTON_ID,
			'text' => Loc::getMessage('STAFFTRACK_OFFICES_CREATE_BUTTON'),
			'dataset' => [
				'testid' => self::CREATE_BUTTON_ID,
			],
			'click' => new JsCode("BX.Event.EventEmitter.emit('" . self::CREATE_OFFICE_CLICK_EVENT . "');"),
		];

		if ($isTariffLocked)
		{
			$params['icon'] = Icon::LOCK;
			$params['click'] = new JsCode(OfficesTariffStub::OFFER_JS);
		}

		Toolbar::addButton(new CreateButton($params), ButtonLocation::AFTER_TITLE);
	}

	private function addUnassignedEmployeesCounter(): void
	{
		Toolbar::addRightCustomHtml(
			'<div id="' . self::UNASSIGNED_COUNTER_ID . '" class="stafftrack-offices-unassigned"'
			. ' data-testid="' . self::UNASSIGNED_COUNTER_ID . '"></div>',
		);
	}

	private function preparePositiveId(mixed $value): ?int
	{
		if (!is_numeric($value))
		{
			return null;
		}

		$id = (int)$value;

		return $id > 0 ? $id : null;
	}
}
