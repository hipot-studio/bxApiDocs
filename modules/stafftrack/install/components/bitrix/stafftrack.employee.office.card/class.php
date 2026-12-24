<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Dictionary\EmployeeLocationBlockMode;
use Bitrix\StaffTrack\Item\EmployeeLocationBlock;
use Bitrix\StaffTrack\Item\EmployeeProfileBlock;
use Bitrix\StaffTrack\Public\Provider\EmployeeLocationBlockProvider;
use Bitrix\StaffTrack\Public\Provider\EmployeeOfficeProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesOnboardingProvider;

Loc::loadMessages(__FILE__);

class StaffTrackEmployeeOfficeCardComponent extends \CBitrixComponent
{
	private const MAP_PAGE_PATH = 'stafftrack/offices/';

	public function onPrepareComponentParams($arParams): array
	{
		$arParams = parent::onPrepareComponentParams($arParams);
		$arParams['USER_ID'] = (int)($arParams['USER_ID'] ?? 0);
		$arParams['VIEWER_ID'] = (int)($arParams['VIEWER_ID'] ?? 0);

		return $arParams;
	}

	public function executeComponent(): void
	{
		$this->arResult = $this->prepareResult();

		$this->includeComponentTemplate();
	}

	protected function prepareResult(): array
	{
		$employeeId = (int)$this->arParams['USER_ID'];
		$viewerId = (int)$this->arParams['VIEWER_ID'];

		$profileBlock = $this->getProfileBlock($viewerId, $employeeId);

		return [
			...$this->getBlockResult($profileBlock?->block, $viewerId, $employeeId),
			...$this->getAssignResult($profileBlock, $viewerId, $employeeId),
		];
	}

	protected function isOnboardingProfilePopupPossible(int $viewerId): bool
	{
		return (new OfficesOnboardingProvider())->isProfilePopupPossible($viewerId);
	}

	protected function getProfileBlock(int $viewerId, int $employeeId): ?EmployeeProfileBlock
	{
		if (!Loader::includeModule('stafftrack'))
		{
			return null;
		}

		return $this->getEmployeeLocationBlockProvider()->getProfileBlock($viewerId, $employeeId, false);
	}

	protected function getEmployeeLocationBlockProvider(): EmployeeLocationBlockProvider
	{
		return new EmployeeLocationBlockProvider();
	}

	protected function canCaptureSnapshot(int $officeId): bool
	{
		return $this->getEmployeeOfficeProvider()->canCaptureSnapshot($officeId);
	}

	protected function getAvailabilityProvider(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function getEmployeeOfficeProvider(): EmployeeOfficeProvider
	{
		return new EmployeeOfficeProvider();
	}

	protected function getSiteDir(): string
	{
		return defined('SITE_DIR') ? SITE_DIR : '/';
	}

	private function getBlockResult(?EmployeeLocationBlock $block, int $viewerId, int $employeeId): array
	{
		if ($block === null)
		{
			$result = $this->getEmptyResult($employeeId);
			$result['IS_TARIFF_LOCKED'] = $this->isTariffStubVisible($viewerId, $employeeId);

			return $result;
		}

		$result = $block->mode === EmployeeLocationBlockMode::ROUTE
			? $this->getRouteResult($block, $employeeId)
			: $this->getOfficeResult($block, $employeeId)
		;
		$result['IS_TARIFF_LOCKED'] = false;
		$result['IS_ONBOARDING_PROFILE_POPUP'] = $result['IS_VISIBLE']
			&& $viewerId !== $employeeId
			&& $this->isOnboardingProfilePopupPossible($viewerId)
		;

		return $result;
	}

	private function getAssignResult(?EmployeeProfileBlock $profileBlock, int $viewerId, int $employeeId): array
	{
		$canAssign = $profileBlock?->canAssign ?? false;

		return [
			'CAN_ASSIGN' => $canAssign,
			'IS_ASSIGN_WIDGET' => $canAssign && $profileBlock?->block === null,
			'IS_OWN_PROFILE' => $viewerId === $employeeId,
			'CURRENT_OFFICE_ID' => $profileBlock?->currentOfficeId,
			'CURRENT_OFFICE_TITLE' => $profileBlock?->currentOfficeTitle,
		];
	}

	private function isTariffStubVisible(int $viewerId, int $employeeId): bool
	{
		return Loader::includeModule('stafftrack')
			&& $this->getAvailabilityProvider()->isTariffLocked()
			&& $this->getEmployeeLocationBlockProvider()->hasBlock($viewerId, $employeeId)
		;
	}

	private function getRouteResult(EmployeeLocationBlock $block, int $employeeId): array
	{
		return [
			'IS_VISIBLE' => true,
			'MODE' => $block->mode->value,
			'EMPLOYEE_ID' => $employeeId,
			'SNAPSHOT_URL' => $block->snapshotUrl,
			'SHOULD_REQUEST_SNAPSHOT' => $block->snapshotUrl === null,
			'SHOULD_REQUEST_ADDRESS' => $block->address === null && $block->pointId !== null,
			'POINT_ID' => $block->pointId,
			'OFFICE_ID' => null,
			'TITLE' => null,
			'ADDRESS' => $block->address,
			'TIME_LABEL' => $this->formatTime($block->dateCreate),
			'PRESENCE' => null,
			'MAP_URL' => $block->mapUrl,
			'AVATAR_URL' => $block->avatarUrl,
		];
	}

	private function getOfficeResult(EmployeeLocationBlock $block, int $employeeId): array
	{
		$officeId = (int)$block->officeId;
		$hasSnapshot = (string)$block->snapshotUrl !== '';

		return [
			'IS_VISIBLE' => $hasSnapshot,
			'MODE' => $block->mode->value,
			'EMPLOYEE_ID' => $employeeId,
			'SNAPSHOT_URL' => $hasSnapshot ? $block->snapshotUrl : null,
			'SHOULD_REQUEST_SNAPSHOT' => !$hasSnapshot && $this->canCaptureSnapshot($officeId),
			'SHOULD_REQUEST_ADDRESS' => false,
			'OFFICE_ID' => $officeId,
			'TITLE' => $block->officeTitle,
			'ADDRESS' => $block->address,
			'TIME_LABEL' => null,
			'PRESENCE' => $hasSnapshot ? $block->presence?->value : null,
			'MAP_URL' => $block->mapUrl,
			'AVATAR_URL' => null,
		];
	}

	private function getEmptyResult(int $employeeId): array
	{
		return [
			'IS_VISIBLE' => false,
			'IS_ONBOARDING_PROFILE_POPUP' => false,
			'MODE' => null,
			'EMPLOYEE_ID' => $employeeId,
			'SNAPSHOT_URL' => null,
			'SHOULD_REQUEST_SNAPSHOT' => false,
			'SHOULD_REQUEST_ADDRESS' => false,
			'OFFICE_ID' => null,
			'TITLE' => null,
			'ADDRESS' => null,
			'TIME_LABEL' => null,
			'PRESENCE' => null,
			'MAP_URL' => $this->getSiteDir() . self::MAP_PAGE_PATH,
			'AVATAR_URL' => null,
		];
	}

	private function formatTime(?string $dateCreate): ?string
	{
		if ($dateCreate === null || $dateCreate === '')
		{
			return null;
		}

		$wallClock = strtotime($dateCreate);
		if ($wallClock === false)
		{
			return null;
		}

		$timeFormat = \Bitrix\Main\Context::getCurrent()->getCulture()->getShortTimeFormat();

		return FormatDate($timeFormat, $wallClock);
	}
}
