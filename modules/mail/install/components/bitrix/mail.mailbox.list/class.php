<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die;
}

use Bitrix\Mail\Access\Model\UserModel;
use Bitrix\Mail\Grid\MailboxSettingsGrid\MailboxGrid;
use Bitrix\Mail\Grid\MailboxSettingsGrid\Settings\MailboxSettings;
use Bitrix\Mail\Grid\SmtpSenderAdminGridPresenter;
use Bitrix\Mail\Helper\Config\Feature;
use Bitrix\Mail\Helper\Config\Guide;
use Bitrix\Mail\Helper\LicenseManager;
use Bitrix\Mail\Helper\MailAccess;
use Bitrix\Mail\Helper\Mailbox\MailboxGridButtonCounterRefreshService;
use Bitrix\Mail\Helper\Mailbox\PasswordlessConnectHelper;
use Bitrix\Mail\Helper\MailboxSettingsGridHelper;
use Bitrix\Mail\Service\SharedSignature\SharedSignatureService;
use Bitrix\Mail\Integration\MailService\OwnerRecheck;
use Bitrix\Mail\Public\Service\MigrationNotice\MigrationNoticeService;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Grid\Options as GridOptions;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Mail\Helper\SmtpSenderOverview;
use Bitrix\Mail\Helper\SmtpSenderSearch;
use Bitrix\Mail\Helper\Mailbox\AdminSmtpMailboxOverview;

class CMailMailboxListComponent extends CBitrixComponent
{
	protected string $filterId = 'MAIL_EMPLOYEE_MAILBOX_LIST';
	protected const DEFAULT_PAGE_SIZE = 20;
	private const SMTP_GRID_ID = 'MAIL_SMTP_SENDER_ADMIN_GRID';
	private const SMTP_FILTER_ID = 'MAIL_SMTP_SENDER_ADMIN_FILTER';
	private const SMTP_NAV_ID = 'nav-mail-smtp-sender-admin';
	private ?MailboxGrid $grid = null;
	private MailboxSettingsGridHelper $mailboxHelper;
	private ?array $nativeAdminOverview = null;
	private ?array $nativeAdminOverviewParams = null;

	public function __construct($component = null)
	{
		parent::__construct($component);
		$this->mailboxHelper = new MailboxSettingsGridHelper();
	}

	public function executeComponent(): void
	{
		Loc::loadMessages(__FILE__);
		$request = \Bitrix\Main\Context::getCurrent()->getRequest();
		if ($request->get('grid_id') === self::SMTP_GRID_ID && $request->get('internal'))
		{
			global $APPLICATION;
			$APPLICATION->RestartBuffer();
			if (!CurrentUser::get()->isAdmin() || !$this->hasSmtpAdminApi() || !check_bitrix_sessid())
			{
				http_response_code(403);
				die('Access denied');
			}
			try
			{
				$grid = $this->prepareSmtpGrid(true);
			}
			catch (\InvalidArgumentException)
			{
				http_response_code(400);
				die('Invalid filter parameters');
			}
			$APPLICATION->IncludeComponent('bitrix:main.ui.grid', '', $grid, $this);
			die();
		}

		$canManage = MailAccess::hasCurrentUserAccessToMailboxGrid();

		if (!$canManage)
		{
			$this->includeComponentTemplate('access_denied');

			return;
		}

		$this->arResult = $this->prepareData();
		$this->arResult['OWNER_RECHECK_AVAILABLE'] = $this->createOwnerRecheck()
			->isAvailable((int)CurrentUser::get()->getId());
		$this->arResult['SMTP_ADMIN_AVAILABLE'] = CurrentUser::get()->isAdmin() && $this->hasSmtpAdminApi();
		if ($this->arResult['SMTP_ADMIN_AVAILABLE'])
		{
			$this->arResult['SMTP_GRID_PARAMS'] = $this->prepareSmtpGrid(false);
		}
		$this->arResult['ACCESS_RIGHTS_ENABLED'] = LicenseManager::isAccessRightsEnabled();
		$this->arResult['MAILBOX_MASS_CONNECT_ENABLED'] = LicenseManager::isMailboxesMassConnectEnabled();
		$this->arResult['IS_PASSWORDLESS_CONNECT_AVAILABLE'] = Feature::isPasswordlessConnectAvailable();
		$this->arResult['MAILBOX_LIST_HINT_NAME'] = Guide::getMailboxListHintOptionName();
		$this->arResult['PASSWORDLESS_SENT_TOTAL_COUNT'] = $this->getPasswordlessSentTotalCount();
		$this->arResult['NEED_HIGHLIGHT_GEAR_BUTTON'] = Feature::isPasswordlessConnectAvailable()
			&& !Guide::wasMailboxListGearHighlightShown();
		$this->arResult['HIGHLIGHT_GEAR_BUTTON_OPTION_NAME'] = Guide::getMailboxListGearHighlightOptionName();
		$this->arResult['HAS_ACCESS_TO_SHARED_SIGNATURES'] = $this->hasAccessToSharedSignatures();
		$this->arResult['MIGRATION_NOTICE_DECISION'] = $this->getMigrationNoticeDecision();
		$this->arResult['MAILBOX_GRID_COUNTER_WATCH_TAG'] = Feature::isMigrationNoticeAvailable()
			? (new MailboxGridButtonCounterRefreshService())->watchForCurrentUser()
			: null;

		$this->includeComponentTemplate();
	}

	private function prepareSmtpGrid(bool $loadRows): array
	{
		$presenter = new SmtpSenderAdminGridPresenter();
		$grid = $presenter->present([]);
		$grid['GRID_ID'] = self::SMTP_GRID_ID;
		$grid['AJAX_MODE'] = 'Y';
		$grid['AJAX_ID'] = '';
		$grid['SHOW_ROW_ACTIONS_MENU'] = true;
		$grid['SHOW_ROW_CHECKBOXES'] = false;
		$grid['SHOW_CHECK_ALL_CHECKBOXES'] = false;
		$grid['SHOW_ACTION_PANEL'] = false;
		$grid['ALLOW_SORT'] = false;
		$grid['ALLOW_ROWS_SORT'] = false;
		$grid['SHOW_PAGINATION'] = true;
		$grid['SHOW_PAGESIZE'] = true;
		$grid['PAGE_SIZES'] = array_map(
			static fn(int $size) => ['NAME' => (string)$size, 'VALUE' => (string)$size],
			[5, 10, 20, 50, 100],
		);
		$grid['SHOW_TOTAL_COUNTER'] = true;
		$grid['ALLOW_HORIZONTAL_SCROLL'] = true;

		$options = new GridOptions(self::SMTP_GRID_ID);
		$navOptions = $options->getNavParams(['nPageSize' => self::DEFAULT_PAGE_SIZE]);
		$pageSize = max(1, min(100, (int)($navOptions['nPageSize'] ?? self::DEFAULT_PAGE_SIZE)));
		$navigation = new PageNavigation(self::SMTP_NAV_ID);
		$navigation->allowAllRecords(false)->setPageSizes([5, 10, 20, 50, 100])->setPageSize($pageSize);
		$navigation->initFromUri();
		$pageSize = max(1, min(100, $navigation->getPageSize()));
		$navigation->setPageSize($pageSize);
		$grid['NAV_OBJECT'] = $navigation;
		$grid['TOTAL_ROWS_COUNT'] = 0;

		if ($loadRows)
		{
			$storage = \Bitrix\Main\Application::getInstance()->getLocalSession('main.ui.filter');
			$rawSearch = $storage[self::SMTP_FILTER_ID]['filter_search'] ?? '';
			$search = SmtpSenderSearch::normalize($rawSearch);
			$filterOptions = new \Bitrix\Main\UI\Filter\Options(self::SMTP_FILTER_ID);
			$search = SmtpSenderSearch::normalize($filterOptions->getSearchString());
			$page = max(1, $navigation->getCurrentPage());
			$offset = min($page - 1, intdiv(PHP_INT_MAX, $pageSize)) * $pageSize;
			$overview = new SmtpSenderOverview();
			$attentionOnly = \Bitrix\Main\Context::getCurrent()->getRequest()->get('smtp_attention') === 'Y';
			$parameters = [
				'attentionOnly' => $attentionOnly,
				'offset' => $offset,
				'limit' => $pageSize,
				'search' => $search,
			];
			$result = $overview->getList($parameters);
			$navigation->setRecordCount((int)$result['total']);
			$lastPage = max(1, $navigation->getPageCount());
			if ($page > $lastPage)
			{
				$navigation->setCurrentPage($lastPage);
				$parameters['offset'] = ($lastPage - 1) * $pageSize;
				$result = $overview->getList($parameters);
			}
			$grid = array_merge($grid, $presenter->present($result['items']));
			$grid['TOTAL_ROWS_COUNT'] = (int)$result['total'];
		}

		return $grid;
	}

	protected function createOwnerRecheck(): OwnerRecheck
	{
		return new OwnerRecheck();
	}

	protected function hasSmtpAdminApi(): bool
	{
		return \Bitrix\Mail\Helper\SmtpAdminCapability::isAvailable();
	}

	/** @return array<string, mixed> */
	private function getMigrationNoticeDecision(): array
	{
		$result = (new MigrationNoticeService())->decideFor(
			(int)CurrentUser::get()->getId(),
			'mailbox_settings',
		);

		return $result->isSuccess() ? $result->getData() : MigrationNoticeService::nothingToShow();
	}

	protected function prepareData(): array
	{
		$result = [];
		$result['GRID_ID'] = $this->filterId;
		$result['FILTER_ID'] = $this->filterId;
		$result['TITLE'] = Loc::getMessage('MAIL_MAILBOX_LIST_TITLE');

		$result = array_merge($result, $this->getAccess());

		$grid = $this->getGrid();
		$grid->processRequest();

		$grid->setRawRowsWithLazyLoadPagination(
			fn(array $ormParams) => $this->getGridDataForCurrentFilter($ormParams),
		);
		if ($this->useNativeAdminOverview())
		{
			$result['SMTP_ATTENTION_COUNT'] = $this->nativeAdminOverview['attentionCount'] ?? 0;
		}

		$result['GRID_PARAMS'] = \Bitrix\Main\Grid\Component\ComponentParams::get(
			$grid,
		);

		$result['GRID_FILTER'] = $grid->getFilter();
		$result['FILTER_PRESETS'] = $grid->getFilter()?->getFilterPresets();

		$result['GRID_PARAMS']['ALLOW_SORT'] = false;
		$result['GRID_PARAMS']['SHOW_PAGINATION'] = true;
		$result['GRID_PARAMS']['SHOW_TOTAL_COUNTER'] = false;
		$result['GRID_PARAMS']['SHOW_PAGESIZE'] = true;

		$result['GRID_PARAMS']['SHOW_ACTION_PANEL'] = false;

		if ($result['HAS_ACCESS_TO_BULK_ACTIONS'])
		{
			$result['GRID_PARAMS']['TOP_ACTION_PANEL_RENDER_TO'] = '.mail-mailbox-list-actionpanel-container';
			$result['GRID_PARAMS']['TOP_ACTION_PANEL_PINNED_MODE'] = true;
			$result['GRID_PARAMS']['TOP_ACTION_PANEL_CLASS'] = 'mail-mailbox-list-action-panel';
			$result['GRID_PARAMS']['ACTION_PANEL_OPTIONS'] = ['MAX_HEIGHT' => 56];
		}

		return $result;
	}

	private function getGrid(): MailboxGrid
	{
		if ($this->grid === null)
		{
			$settings = new MailboxSettings([
				'ID' => $this->filterId,
			]);

			$this->grid = new MailboxGrid($settings);
			$this->grid->setTotalCountCalculator(
				fn() => $this->getGridTotalCountForCurrentFilter(),
			);
		}

		return $this->grid;
	}

	protected function getGridDataForCurrentFilter(array $ormParams): array
	{
		if ($this->useNativeAdminOverview())
		{
			$filterData = $this->getCurrentFilterData();
			$attentionOnly = ($filterData['SMTP_ATTENTION'] ?? '') === 'Y';
			$params = [
				'filter' => $filterData,
				'limit' => (int)($ormParams['limit'] ?? self::DEFAULT_PAGE_SIZE),
				'offset' => (int)($ormParams['offset'] ?? 0),
				'attentionOnly' => $attentionOnly,
			];
			if ($this->nativeAdminOverviewParams !== $params)
			{
				$this->nativeAdminOverview = $this->createAdminOverview()->getNativeList(
					$filterData,
					$params['limit'],
					$params['offset'],
					$attentionOnly,
				);
				$this->nativeAdminOverviewParams = $params;
			}

			return $this->nativeAdminOverview['items'];
		}

		return $this->getMailboxHelper()->getGridDataWithOrmParams(
			$ormParams,
			$this->getCurrentFilterData(),
		);
	}

	protected function getGridTotalCountForCurrentFilter(): int
	{
		if ($this->useNativeAdminOverview())
		{
			if ($this->nativeAdminOverview === null)
			{
				$this->getGridDataForCurrentFilter(['limit' => 1, 'offset' => PHP_INT_MAX]);
			}

			return $this->nativeAdminOverview['total'];
		}

		return $this->getMailboxHelper()->getTotalCount($this->getCurrentFilterData());
	}

	protected function createAdminOverview(): AdminSmtpMailboxOverview
	{
		return new AdminSmtpMailboxOverview($this->getMailboxHelper());
	}

	private function useNativeAdminOverview(): bool
	{
		return CurrentUser::get()->isAdmin() && $this->hasSmtpAdminApi();
	}

	protected function getCurrentFilterData(): array
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return (new \Bitrix\Main\UI\Filter\Options($this->filterId))->getFilter();
		}
		$request = \Bitrix\Main\Context::getCurrent()->getRequest();
		$attention = $request->isPost() && check_bitrix_sessid()
			? $request->getPost('SMTP_ATTENTION')
			: null
		;
		return AdminSmtpMailboxOverview::getNativeFilterData($this->filterId, $attention === 'Y');
	}

	protected function getMailboxHelper(): MailboxSettingsGridHelper
	{
		return $this->mailboxHelper;
	}

	private function getAccess(): array
	{
		$accessValues = [];

		$accessValues['HAS_ACCESS_TO_MASS_CONNECT'] = MailAccess::hasCurrentUserAccessToMassConnect();
		$accessValues['HAS_ACCESS_TO_BULK_ACTIONS'] = MailAccess::hasCurrentUserAccessToMassMailboxActions();
		$accessValues['HAS_ACCESS_TO_EDIT_PERMISSIONS'] = MailAccess::hasCurrentUserAccessToPermission();
		// The same check the control panel of the company mail admits by
		$accessValues['IS_PORTAL_ADMIN'] = UserModel::createFromId((int)CurrentUser::get()->getId())->isAdmin();

		return $accessValues;
	}

	/**
	 * Whether the way into the shared signatures is offered in the gear menu: without the right to
	 * manage them the item is hidden — behind it there would be a screen the user may not manage anyway.
	 */
	private function hasAccessToSharedSignatures(): bool
	{
		return SharedSignatureService::canManageSharedScope();
	}

	private function getPasswordlessSentTotalCount(): int
	{
		if (
			!Feature::isPasswordlessConnectAvailable()
			|| !MailAccess::hasCurrentUserAccessToMassConnect()
		)
		{
			return 0;
		}

		return PasswordlessConnectHelper::getSentTotalCount();
	}
}
