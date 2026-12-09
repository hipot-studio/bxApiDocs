<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Public\Provider\Delivery\DeliveriesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesMapProvider;

Loc::loadMessages(__FILE__);

class StaffTrackDeliveriesComponent extends \CBitrixComponent
{
	public function executeComponent(): void
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return;
		}

		$this->arResult = $this->prepareResult();

		$this->includeComponentTemplate();
	}

	protected function prepareResult(): array
	{
		if (!$this->getAvailabilityProvider()->isAvailable($this->getCurrentUserId()))
		{
			return [
				'IS_AVAILABLE' => false,
			];
		}

		$result = [
			'IS_AVAILABLE' => true,
			'PAGE_TITLE' => Loc::getMessage('STAFFTRACK_DELIVERIES_PAGE_TITLE'),
		];

		$mapProvider = $this->getMapProvider();
		if (!$mapProvider->isMapAvailable())
		{
			return $result + [
				'IS_MAP_AVAILABLE' => false,
				'STUB_TITLE' => Loc::getMessage('STAFFTRACK_DELIVERIES_STUB_TITLE'),
				'STUB_DESC' => Loc::getMessage('STAFFTRACK_DELIVERIES_STUB_DESC'),
			];
		}

		return $result + [
			'IS_MAP_AVAILABLE' => true,
			'ENTRY_PARAMS' => [
				'map' => $mapProvider->getMapParams(),
				'today' => $this->getUserToday(),
			],
		];
	}

	protected function getAvailabilityProvider(): DeliveriesAvailabilityProvider
	{
		return new DeliveriesAvailabilityProvider();
	}

	protected function getMapProvider(): OfficesMapProvider
	{
		return new OfficesMapProvider();
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	/**
	 * Offset of the time zone of the current user from the server one, in seconds.
	 */
	protected function getUserTimeOffset(): int
	{
		return (int)\CTimeZone::GetOffset();
	}

	private function getUserToday(): string
	{
		return date('Y-m-d', time() + $this->getUserTimeOffset());
	}
}
