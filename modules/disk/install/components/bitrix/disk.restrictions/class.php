<?php

declare(strict_types=1);

use Bitrix\Disk\Internal\Interface\DepartmentDirectoryInterface;
use Bitrix\Disk\Internal\Service\Quota\QuotaGridPageReader;
use Bitrix\Disk\Internal\Service\Quota\QuotaGridRows;
use Bitrix\Disk\Internal\Service\Quota\QuotaListFilter;
use Bitrix\Disk\Internal\Service\Quota\QuotaListProvider;
use Bitrix\Disk\Internal\Service\Quota\QuotaSizeFormatter;
use Bitrix\Disk\Internal\Service\Quota\QuotaTableSettings;
use Bitrix\Disk\Internal\Service\UserProfilePathTemplate;
use Bitrix\Disk\Public\Enum\RestrictionPolicy;
use Bitrix\Disk\Public\Provider\RestrictionsAvailabilityProvider;
use Bitrix\Main\Context;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Grid\Options as GridOptions;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\UI\PageNavigation;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

Loc::loadMessages(__FILE__);

/**
 * Page shell of the Disk restrictions section: it decides which sections may be shown and hands
 * the page over to the extension.
 *
 * The section is portal-wide administration, so it repeats the check of the API it talks to -
 * a full administrator of the portal and a restriction applied here. A page opened by its
 * address alone answers the same way the menu behaves.
 *
 * Every restriction is a section of its own, and the availability of each is decided before the
 * page is drawn: the composition travels with the page rather than being asked for afterwards.
 * The page refuses to open only when no section is left to show.
 */
class DiskRestrictionsComponent extends CBitrixComponent
{
	private const EXTENSION = 'disk.restrictions-settings';
	private const CONTAINER_ID = 'disk-restrictions-settings';
	private const QUOTA_FILTER_CONTAINER_SUFFIX = '-quota-filter';
	private const QUOTA_GRID_HOST_SUFFIX = '-quota-grid';
	private const QUOTA_PAGE_SIZE = 50;
	private const QUOTA_NAVIGATION_ID = 'disk-restrictions-quota-page';

	/** Restrictions the section holds, in the order the page shows them. */
	private const SECTION_POLICIES = [
		RestrictionPolicy::Quota,
		RestrictionPolicy::Formats,
	];

	/**
	 * @param array<string, mixed> $params Parameters the page shell is included with.
	 * @return array<string, mixed>
	 */
	public function onPrepareComponentParams($params): array
	{
		$params['TITLE_DRAWN_BY_LAYOUT'] = (bool)($params['TITLE_DRAWN_BY_LAYOUT'] ?? false);

		return $params;
	}

	public function executeComponent(): void
	{
		if (!Loader::includeModule('disk'))
		{
			ShowError(Loc::getMessage('DISK_RESTRICTIONS_MODULE_NOT_INSTALLED'));

			return;
		}

		$this->arResult = $this->buildResult();

		$this->setPageTitle();

		$this->includeComponentTemplate();
	}

	private function buildResult(): array
	{
		$isAdmin = CurrentUser::get()->isAdmin();
		$sections = $isAdmin ? $this->collectAvailableSections() : [];
		$quotaFilter = $this->resolveQuotaFilter($sections);

		return [
			'EXTENSION' => self::EXTENSION,
			'CONTAINER_ID' => self::CONTAINER_ID,
			'SECTIONS' => $sections,
			'INITIAL_SECTION' => $sections[0] ?? null,
			'QUOTA_FILTER' => $quotaFilter,
			'QUOTA_FILTER_FIELDS' => $quotaFilter === null
				? []
				: ServiceLocator::getInstance()->get(QuotaListFilter::class)->getFields(),
			'QUOTA_GRID' => $this->resolveQuotaGrid($sections),
			// The layout of a standalone page draws the title of the section out of setTitle(), so
			// the rail below it would name the same page a second time.
			'SHOW_RAIL_TITLE' => !$this->arParams['TITLE_DRAWN_BY_LAYOUT'],
			'ERROR' => $this->resolveError($isAdmin, $sections),
		];
	}

	/**
	 * The filter of the limits list is drawn by main.ui.filter on the page, hidden, and the interface
	 * moves it into the section of limits: its options and presets stay those of the standard filter.
	 * A page that shows no limits draws no filter of them.
	 *
	 * @param string[] $sections Sections the administrator may open.
	 * @return array{id: string, containerId: string, departmentsAvailable: bool}|null
	 */
	private function resolveQuotaFilter(array $sections): ?array
	{
		if (!in_array(RestrictionPolicy::Quota->value, $sections, true))
		{
			return null;
		}

		return [
			'id' => QuotaListFilter::FILTER_ID,
			'containerId' => self::CONTAINER_ID . self::QUOTA_FILTER_CONTAINER_SUFFIX,
			'departmentsAvailable' => ServiceLocator::getInstance()
				->get(DepartmentDirectoryInterface::class)
				->isAvailable()
			,
		];
	}

	/**
	 * Everything main.ui.grid draws the limits list from: the template places the grid in a hidden
	 * node and the interface moves it into the section of limits. A page that shows no limits draws
	 * no grid of them.
	 *
	 * @param string[] $sections Sections the administrator may open.
	 * @return array{
	 *     GRID_ID: string,
	 *     HOST_ID: string,
	 *     HEADERS: array[],
	 *     ROWS: array[],
	 *     NAV_OBJECT: PageNavigation,
	 *     TOTAL: int,
	 *     STUB: string|null
	 * }|null
	 */
	private function resolveQuotaGrid(array $sections): ?array
	{
		if (!in_array(RestrictionPolicy::Quota->value, $sections, true))
		{
			return null;
		}

		$locator = ServiceLocator::getInstance();
		$userId = (int)CurrentUser::get()->getId();
		$headers = $this->buildQuotaGridHeaders();

		$navigation = new PageNavigation(self::QUOTA_NAVIGATION_ID);
		$navigation->setPageSize(self::QUOTA_PAGE_SIZE);
		$navigation->allowAllRecords(false);
		$navigation->initFromUri();

		// A just applied filter reloads the grid by its base URL, which may still hold an old page.
		if (Context::getCurrent()->getRequest()->get('clear_nav') === 'Y')
		{
			$navigation->setCurrentPage(1);
		}

		$options = new GridOptions(QuotaListFilter::FILTER_ID);
		$visibleColumns = QuotaTableSettings::syncGridColumns($userId, $options, array_column($headers, 'id'));

		$page = $locator->get(QuotaGridPageReader::class)->read(
			$navigation,
			$options->getSorting()['sort'],
			$visibleColumns,
		);

		$rows = new QuotaGridRows(
			$locator->get(QuotaSizeFormatter::class),
			$locator->get(UserProfilePathTemplate::class)->resolve($userId),
		);

		return [
			'GRID_ID' => QuotaListFilter::FILTER_ID,
			'HOST_ID' => self::CONTAINER_ID . self::QUOTA_GRID_HOST_SUFFIX,
			'HEADERS' => $headers,
			'ROWS' => $rows->build($page['items'], $page['total']),
			'NAV_OBJECT' => $navigation,
			'TOTAL' => $page['total'],
			'STUB' => $this->buildQuotaGridStub($page['failed'], $page['total'], $page['isFilterApplied']),
			// The phrase lives in the lang file of the class, so the template is handed the text.
			'SETTINGS_TITLE' => (string)Loc::getMessage('DISK_RESTRICTIONS_GRID_SETTINGS_TITLE'),
		];
	}

	/**
	 * @return array[] Columns in the format of main.ui.grid.
	 */
	private function buildQuotaGridHeaders(): array
	{
		$headers = [
			$this->buildQuotaGridHeader(QuotaGridRows::COLUMN_EMPLOYEE, 'DISK_RESTRICTIONS_GRID_COLUMN_EMPLOYEE'),
		];

		if (ServiceLocator::getInstance()->get(DepartmentDirectoryInterface::class)->isAvailable())
		{
			$headers[] = $this->buildQuotaGridHeader(
				QuotaGridRows::COLUMN_DEPARTMENT,
				'DISK_RESTRICTIONS_GRID_COLUMN_DEPARTMENT',
			);
		}

		$headers[] = $this->buildQuotaGridHeader(
			QuotaGridRows::COLUMN_QUOTA,
			'DISK_RESTRICTIONS_GRID_COLUMN_QUOTA',
			QuotaListProvider::SORT_QUOTA,
		);
		$headers[] = $this->buildQuotaGridHeader(
			QuotaGridRows::COLUMN_USED,
			'DISK_RESTRICTIONS_GRID_COLUMN_USED',
			QuotaListProvider::SORT_USED,
		);
		$headers[] = $this->buildQuotaGridHeader(
			QuotaGridRows::COLUMN_USAGE,
			'DISK_RESTRICTIONS_GRID_COLUMN_USAGE',
			QuotaListProvider::SORT_USAGE,
		);

		return $headers;
	}

	private function buildQuotaGridHeader(string $id, string $messageCode, ?string $sort = null): array
	{
		$header = [
			'id' => $id,
			'name' => (string)Loc::getMessage($messageCode),
			'default' => true,
		];

		if ($sort !== null)
		{
			$header['sort'] = $sort;
		}

		return $header;
	}

	/**
	 * What the grid shows in place of the rows, as one string of markup.
	 *
	 * The core escapes the parameters of a component, the strings inside an array included, and the
	 * grid takes that back only for a stub that is one string: a button handed over as the description
	 * of an array stub stands on the page as text. The markup here is fixed and every text in it is
	 * escaped once, so nothing from outside reaches the page as markup. The button is handled by the
	 * section, which listens for clicks inside the grid.
	 *
	 * @return string|null Nothing when there are rows to show.
	 */
	private function buildQuotaGridStub(bool $failed, int $total, bool $isFilterApplied): ?string
	{
		if ($failed)
		{
			return $this->renderQuotaGridStub(
				$this->encodeMessage('DISK_RESTRICTIONS_GRID_LOAD_ERROR_TITLE'),
				'<div role="alert" data-testid="disk-restrictions-quota-error">'
					. $this->encodeMessage('DISK_RESTRICTIONS_GRID_LOAD_ERROR')
					. '</div>',
			);
		}

		if ($total > 0)
		{
			return null;
		}

		if ($isFilterApplied)
		{
			return $this->renderQuotaGridStub(
				$this->encodeMessage('DISK_RESTRICTIONS_GRID_FILTER_EMPTY'),
				'<button type="button" class="ui-btn ui-btn-sm ui-btn-light-border"'
					. ' data-role="disk-quota-filter-reset"'
					. ' data-testid="disk-restrictions-quota-filter-reset-btn">'
					. $this->encodeMessage('DISK_RESTRICTIONS_GRID_FILTER_RESET')
					. '</button>',
			);
		}

		return $this->renderQuotaGridStub(
			'<div data-testid="disk-restrictions-quota-empty">'
				. $this->encodeMessage('DISK_RESTRICTIONS_GRID_EMPTY')
				. '</div>',
		);
	}

	/**
	 * The two blocks the grid itself draws for a stub given as an array, so a stub in one string looks
	 * the same as any other stub of the portal.
	 */
	private function renderQuotaGridStub(string $title, string $description = ''): string
	{
		$stub = '<div class="main-grid-empty-block-title">' . $title . '</div>';
		if ($description !== '')
		{
			$stub .= '<div class="main-grid-empty-block-description">' . $description . '</div>';
		}

		return $stub;
	}

	private function encodeMessage(string $code): string
	{
		return HtmlFilter::encode((string)Loc::getMessage($code));
	}

	/**
	 * @return string[] Sections the portal applies, named by their policies.
	 */
	private function collectAvailableSections(): array
	{
		$provider = $this->getAvailabilityProvider();
		$sections = [];

		foreach (self::SECTION_POLICIES as $policy)
		{
			if ($provider->isApplied($policy))
			{
				$sections[] = $policy->value;
			}
		}

		return $sections;
	}

	/**
	 * @param bool $isAdmin Whether the section is opened by a full administrator of the portal.
	 * @param string[] $sections Sections the administrator may open.
	 * @return string|null
	 */
	private function resolveError(bool $isAdmin, array $sections): ?string
	{
		if (!$isAdmin)
		{
			return (string)Loc::getMessage('DISK_RESTRICTIONS_ACCESS_DENIED');
		}

		if (empty($sections))
		{
			return (string)Loc::getMessage('DISK_RESTRICTIONS_UNAVAILABLE');
		}

		return null;
	}

	private function getAvailabilityProvider(): RestrictionsAvailabilityProvider
	{
		return ServiceLocator::getInstance()->get('disk.restrictionsAvailabilityProvider');
	}

	private function setPageTitle(): void
	{
		global $APPLICATION;

		$APPLICATION->setTitle(Loc::getMessage('DISK_RESTRICTIONS_PAGE_TITLE'));
	}
}
