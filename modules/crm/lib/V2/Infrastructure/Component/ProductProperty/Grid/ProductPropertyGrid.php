<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid;

use Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Column\Provider as ColumnProvider;
use Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Panel\Provider as PanelProvider;
use Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Row\Action\Provider as RowActionProvider;
use Bitrix\Crm\V2\Infrastructure\Component\ProductProperty\Grid\Row\Assembler as RowAssembler;
use Bitrix\Crm\V2\Internal\Integration\IBlock\ProductPropertyProvider;
use Bitrix\Crm\V2\Internal\Service\ProductProperty\GridFilter;
use Bitrix\Main\Filter\Component\ComponentParams as FilterComponentParams;
use Bitrix\Main\Filter\DataProvider as FilterDataProvider;
use Bitrix\Main\Filter\Filter;
use Bitrix\Main\Filter\Settings as FilterSettings;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Component\ComponentParams;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Pagination\PaginationFactory;
use Bitrix\Main\Grid\Panel\Panel;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\UI\PageNavigation;

Loc::loadMessages(__FILE__);

final class ProductPropertyGrid extends Grid
{
	public const GRID_ID = 'CRM_PRODUCTPROPS_LIST';
	public const PAGE_SIZE = 20;

	private readonly ProductPropertyProvider $provider;
	private readonly GridFilter $normalizer;
	private array $effectiveFilter = [];
	private int $scopeCount = 0;

	public function __construct(
		Settings $settings,
		private readonly int $iblockId,
		private readonly string $editUrlTemplate,
		private readonly array $columnNames,
		private readonly array $typeNames,
		private readonly string $editText,
		private readonly string $deleteText,
		?ProductPropertyProvider $provider = null,
		?GridFilter $normalizer = null,
	)
	{
		parent::__construct($settings);
		$this->provider = $provider ?? new ProductPropertyProvider();
		$this->normalizer = $normalizer ?? new GridFilter();
	}

	public function getComponentParams(array $additionalParams = []): array
	{
		$this->effectiveFilter = $this->normalizedFilter();
		$this->scopeCount = $this->provider->getCount($this->effectiveFilter, $this->iblockId);
		$pagination = $this->getPagination();
		$pagination->setPageSize(self::PAGE_SIZE);
		$pagination->setRecordCount($this->scopeCount);
		$pagination->setCurrentPage(min($pagination->getCurrentPage(), max(1, $pagination->getPageCount())));
		$sorting = $this->getOptions()->getSorting(['sort' => ['SORT' => 'ASC']]);
		$order = is_array($sorting['sort'] ?? null) ? $sorting['sort'] : [];
		try
		{
			$order = $this->normalizer->order($order);
		}
		catch (\InvalidArgumentException)
		{
			$order = $this->normalizer->order([]);
		}
		$rows = $this->provider->getPage(
			$this->effectiveFilter, $order, $pagination->getCurrentPage(), $this->iblockId,
		);
		$rows = array_values(array_filter($rows, function (array $row): bool {
			$userType = (string)($row['USER_TYPE'] ?? '');

			return $userType === '' || isset($this->typeNames[$row['PROPERTY_TYPE'] . ':' . $userType]);
		}));
		$this->setRawRows($rows);

		return ComponentParams::get($this, $additionalParams + [
			'SHOW_PAGESIZE' => false,
			'PAGE_SIZES' => [],
			'USE_CHECKBOX_LIST_FOR_SETTINGS_POPUP' => true,
		]);
	}

	public function getFilterParams(): array
	{
		return FilterComponentParams::get($this->getFilter(), [
			'GRID_ID' => self::GRID_ID,
			'ENABLE_LIVE_SEARCH' => false,
		]);
	}

	public function getScopeCount(): int
	{
		return $this->scopeCount;
	}

	public function getEffectiveFilter(): array
	{
		return $this->effectiveFilter;
	}

	public function getClientFilter(): array
	{
		$filter = $this->effectiveFilter;
		if (isset($filter['PROPERTY_TYPE'], $filter['USER_TYPE']))
		{
			$filter['PROPERTY_TYPE'] .= ':' . $filter['USER_TYPE'];
			unset($filter['USER_TYPE']);
		}

		return $filter;
	}

	protected function createColumns(): Columns
	{
		return new Columns(new ColumnProvider($this->columnNames));
	}

	protected function createRows(): Rows
	{
		return new Rows(
			new RowAssembler($this->getVisibleColumnsIds(), $this->editUrlTemplate, $this->typeNames),
			new RowActionProvider($this->editUrlTemplate, $this->editText, $this->deleteText),
		);
	}

	protected function createPanel(): ?Panel
	{
		return new Panel(new PanelProvider(
			$this->deleteText,
			$this->editText,
			fn(): array => [$this->scopeCount, $this->getClientFilter()],
		));
	}

	protected function createFilter(): ?Filter
	{
		$names = $this->columnNames;
		$types = $this->typeNames;
		$provider = new class($names, $types) extends FilterDataProvider {
			private FilterSettings $settings;

			public function __construct(private readonly array $names, private readonly array $types)
			{
				$this->settings = new FilterSettings(['ID' => ProductPropertyGrid::GRID_ID]);
			}

			public function getSettings(): FilterSettings
			{
				return $this->settings;
			}

			public function prepareFields(): array
			{
				$fields = [];
				foreach (['NAME', 'XML_ID', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'PROPERTY_TYPE'] as $id)
				{
					$params = ['name' => $this->names[$id] ?? $id, 'default' => $id === 'NAME'];
					if ($id === 'PROPERTY_TYPE' || in_array($id, ['ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE'], true))
					{
						$params['type'] = 'list';
						$params['data'] = ['items' => $id === 'PROPERTY_TYPE'
							? $this->types
							: [
								'Y' => Loc::getMessage('MAIN_YES') ?? 'Y',
								'N' => Loc::getMessage('MAIN_NO') ?? 'N',
							]];
					}
					$fields[$id] = $this->createField($id, $params);
				}

				return $fields;
			}

			public function prepareFieldData($fieldID): ?array
			{
				return null;
			}

			public function prepareFilterValue(array $rawFilterValue): array
			{
				$name = $rawFilterValue['NAME'] ?? null;
				if (is_string($name) && trim($name) !== '')
				{
					$rawFilterValue['NAME'] = trim($name);

					return $rawFilterValue;
				}

				$find = $rawFilterValue['FIND'] ?? null;
				$find = is_string($find) ? trim($find) : '';
				if ($find !== '' && (!isset($rawFilterValue['NAME']) || $rawFilterValue['NAME'] === ''))
				{
					$rawFilterValue['NAME'] = $find;
				}

				return $rawFilterValue;
			}
		};

		return new Filter(self::GRID_ID, $provider);
	}

	protected function createPagination(): ?PageNavigation
	{
		$pagination = (new PaginationFactory($this, null))->create();
		$pagination->setPageSize(self::PAGE_SIZE);
		$pagination->setPageSizes([self::PAGE_SIZE]);

		return $pagination;
	}

	private function normalizedFilter(): array
	{
		$uiFilter = $this->getFilter()->getValue();
		$allowed = array_fill_keys([
			'NAME', 'XML_ID', 'ACTIVE', 'IS_REQUIRED', 'MULTIPLE', 'FILTRABLE', 'PROPERTY_TYPE',
		], true);
		$input = array_intersect_key(is_array($uiFilter) ? $uiFilter : [], $allowed);

		return $this->normalizer->normalize($input);
	}
}
