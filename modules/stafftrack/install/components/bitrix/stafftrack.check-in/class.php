<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\StaffTrack\Infrastructure\Component\OfficesTariffStub;
use Bitrix\StaffTrack\Public\Provider\CheckInFocusProvider;
use Bitrix\StaffTrack\Public\Provider\CheckInSectionUrlProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesAvailabilityProvider;
use Bitrix\StaffTrack\Public\Provider\OfficesMapProvider;
use Bitrix\StaffTrack\Public\Services\EmployeeRouteAccessService;
use Bitrix\UI\Buttons\CreateButton;
use Bitrix\UI\Buttons\Icon;
use Bitrix\UI\Buttons\JsCode;
use Bitrix\UI\Toolbar\ButtonLocation;
use Bitrix\UI\Toolbar\Facade\Toolbar;

Loc::loadMessages(__FILE__);

class StaffTrackCheckInComponent extends \CBitrixComponent
{
	private const PAGE_POINT = 'point';
	private const PAGE_EMPLOYEE = 'employee';
	private const URL_TEMPLATES = [
		self::PAGE_POINT => 'point/#CHECK_IN_ID#/',
		self::PAGE_EMPLOYEE => 'employee/#USER_ID#/',
	];
	private const PAGE_ID_VARIABLES = [
		self::PAGE_POINT => 'CHECK_IN_ID',
		self::PAGE_EMPLOYEE => 'USER_ID',
	];
	private const BLOCK_ID_MAX_LENGTH = 255;
	private const CREATE_BUTTON_ID = 'stafftrack-check-in-create-button';
	private const SEARCH_CONTAINER_ID = 'stafftrack-check-in-search';

	public function onPrepareComponentParams($arParams): array
	{
		$arParams = parent::onPrepareComponentParams($arParams);
		$sefFolder = $arParams['SEF_FOLDER'] ?? null;
		$arParams['SEF_FOLDER'] = is_string($sefFolder) && $sefFolder !== ''
			? $sefFolder
			: SITE_DIR . CheckInSectionUrlProvider::SECTION_PATH
		;

		return $arParams;
	}

	public function executeComponent(): void
	{
		if (!$this->isSectionAvailable())
		{
			$this->redirect(SITE_DIR);

			return;
		}

		$variables = [];
		$page = \CComponentEngine::parseComponentPath(
			$this->arParams['SEF_FOLDER'],
			self::URL_TEMPLATES,
			$variables,
			$this->getRequestUrl(),
		);
		$entityId = is_string($page) && isset(self::PAGE_ID_VARIABLES[$page])
			? $this->preparePositiveId($variables[self::PAGE_ID_VARIABLES[$page]] ?? null)
			: null
		;

		if ($entityId === null)
		{
			$this->redirect(SITE_DIR);

			return;
		}

		$this->arResult = $this->prepareResult($page, $entityId);

		$this->includeComponentTemplate($page);
	}

	protected function prepareResult(string $page, int $entityId): array
	{
		if ($this->getAvailabilityProvider()->isTariffLocked())
		{
			return [
				'PAGE' => $page,
				'PAGE_TITLE' => Loc::getMessage('STAFFTRACK_CHECK_IN_PAGE_TITLE'),
				'IS_TARIFF_LOCKED' => true,
				'IS_MAP_AVAILABLE' => false,
				'MAP_PARAMS' => [
					'route' => null,
					'focusOfficeId' => null,
				],
				'LOCKED_HEADER' => $this->prepareLockedHeader(),
			];
		}

		$mapProvider = $this->getMapProvider();
		$isMapAvailable = $mapProvider->isMapAvailable();
		$isPointPage = $page === self::PAGE_POINT;

		$mapParams = $isMapAvailable ? $mapProvider->getMapParams() : [];
		$mapParams['route'] = null;
		$mapParams['focusOfficeId'] = $isPointPage
			? null
			: $this->preparePositiveId(Context::getCurrent()->getRequest()->getQuery('office_id'))
		;

		if ($isMapAvailable)
		{
			$mapParams['route'] = $isPointPage
				? $this->buildPointRoute($entityId)
				: $this->buildEmployeeRoute($entityId)
			;
		}

		return [
			'PAGE' => $page,
			'PAGE_TITLE' => Loc::getMessage('STAFFTRACK_CHECK_IN_PAGE_TITLE'),
			'IS_TARIFF_LOCKED' => false,
			'IS_MAP_AVAILABLE' => $isMapAvailable,
			'MAP_PARAMS' => $mapParams,
		];
	}

	/**
	 * @return array{searchContainerId?: string}
	 */
	private function prepareLockedHeader(): array
	{
		if ($this->getCurrentUserId() <= 0 || !Loader::includeModule('ui'))
		{
			return [];
		}

		Toolbar::addButton(
			new CreateButton([
				'id' => self::CREATE_BUTTON_ID,
				'text' => Loc::getMessage('STAFFTRACK_CHECK_IN_CREATE_BUTTON'),
				'icon' => Icon::LOCK,
				'dataset' => [
					'testid' => self::CREATE_BUTTON_ID,
				],
				'click' => new JsCode(OfficesTariffStub::OFFER_JS),
			]),
			ButtonLocation::AFTER_TITLE,
		);

		return ['searchContainerId' => self::SEARCH_CONTAINER_ID];
	}

	protected function redirect(string $url): void
	{
		LocalRedirect($url);
	}

	protected function getMapProvider(): OfficesMapProvider
	{
		return new OfficesMapProvider();
	}

	protected function getAvailabilityProvider(): OfficesAvailabilityProvider
	{
		return new OfficesAvailabilityProvider();
	}

	protected function getRouteAccessService(): EmployeeRouteAccessService
	{
		return new EmployeeRouteAccessService();
	}

	protected function getFocusProvider(): CheckInFocusProvider
	{
		return new CheckInFocusProvider();
	}

	protected function getCurrentUserId(): int
	{
		return (int)CurrentUser::get()->getId();
	}

	private function isSectionAvailable(): bool
	{
		return
			$this->getRouteAccessService()->isIntranetUser($this->getCurrentUserId())
			&& $this->getAvailabilityProvider()->isAvailable()
		;
	}

	private function getRequestUrl(): string
	{
		$page = (string)Context::getCurrent()->getRequest()->getRequestedPage();

		return str_ends_with($page, '/') ? $page . 'index.php' : $page;
	}

	private function buildPointRoute(int $checkInId): ?array
	{
		$request = Context::getCurrent()->getRequest();
		$messageId = $this->preparePositiveId($request->getPost('messageId'));
		$blockId = $this->prepareBlockId($request->getPost('blockId'));

		$focus = $this->getFocusProvider()->resolveByCheckIn(
			$this->getCurrentUserId(),
			$checkInId,
			$messageId ?? 0,
			$blockId ?? '',
		);

		if ($focus === null)
		{
			return null;
		}

		return [
			'employeeId' => $focus->employeeId,
			'checkInId' => $focus->checkInId,
			'messageId' => $messageId,
			'blockId' => $blockId,
			'date' => null,
		];
	}

	private function buildEmployeeRoute(int $employeeId): ?array
	{
		if (!$this->getRouteAccessService()->canViewRoute($this->getCurrentUserId(), $employeeId))
		{
			return null;
		}

		$date = Context::getCurrent()->getRequest()->getQuery('date');

		return [
			'employeeId' => $employeeId,
			'checkInId' => null,
			'messageId' => null,
			'blockId' => null,
			'date' => is_string($date) && CheckInSectionUrlProvider::isDate($date) ? $date : null,
		];
	}

	private function preparePositiveId(mixed $value): ?int
	{
		if (is_int($value))
		{
			return $value > 0 ? $value : null;
		}

		if (!is_string($value) || preg_match('/^\d{1,18}$/D', $value) !== 1)
		{
			return null;
		}

		$id = (int)$value;

		return $id > 0 ? $id : null;
	}

	private function prepareBlockId(mixed $value): ?string
	{
		if (!is_string($value) || $value === '' || mb_strlen($value) > self::BLOCK_ID_MAX_LENGTH)
		{
			return null;
		}

		return preg_match('/[\x00-\x1F\x7F]/', $value) === 1 ? null : $value;
	}
}
