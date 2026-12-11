<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\DuplicateSearch;

use Bitrix\Crm\V2\Internal\Entity\Duplicate\ExclusionQuery;
use Bitrix\Crm\V2\Internal\Service\Duplicate\ExclusionReader;
use Bitrix\Crm\V2\Infrastructure\Component\DuplicateSearch\Panel\Provider as PanelProvider;
use Bitrix\Main\Grid\Component\ComponentParams;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Grid\Column\Type;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Panel\Panel;
use Bitrix\Main\Grid\Row\Assembler\EmptyRowAssembler;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\UI\PageNavigation;
use Bitrix\Main\Web\Json;

final class ExclusionGrid extends Grid
{
	public const GRID_ID = 'CRM_DUPLICATE_SEARCH_EXCLUSIONS';
	public const PAGE_SIZE = 20;
	private array $effectiveFilter = [];
	private bool $isFilterValid = true;

	public function __construct(
		Settings $settings,
		private readonly int $userId,
		private readonly int $entityTypeId,
		private readonly array $columnNames,
		private readonly string $search,
		private readonly array $filterValues = [],
	)
	{
		parent::__construct($settings);
	}

	public function getComponentParams(array $additionalParams = []): array
	{
		$reader = new ExclusionReader();
		$pagination = $this->getPagination();
		$pageSize = in_array($pagination->getPageSize(), [20, 50, 100], true)
			? $pagination->getPageSize()
			: self::PAGE_SIZE;
		$pagination->setPageSize($pageSize);
		$pagination->setPageSizes([20, 50, 100]);
		$this->effectiveFilter = $this->normalizedFilter();
		$query = new ExclusionQuery(
			filter: $this->effectiveFilter,
			sortBy: $this->getSortField(),
			direction: $this->getSortDirection(),
			pageSize: $pageSize,
		);
		$count = $this->isFilterValid
			? $reader->countReadable($this->userId, $this->entityTypeId, $query)
			: 0;
		$pagination->setRecordCount($count);
		$pagination->setCurrentPage(min($pagination->getCurrentPage(), max(1, $pagination->getPageCount())));

		$page = $this->isFilterValid
			? $reader->read(
				$this->userId,
				$this->entityTypeId,
				$query,
				$pagination->getOffset(),
			)
			: ['items' => [], 'hasMore' => false];
		$this->setRawRows(array_map(fn(array $item): array => [
			'ID' => $item['entityId'],
			'CAN_RESTORE' => $item['canRestore'],
			'TITLE' => '<a href="' . htmlspecialcharsbx($item['detailUrl']) . '">'
				. htmlspecialcharsbx($item['title']) . '</a>',
			'RESTORE' => '<button type="button" class="ui-btn ui-btn-xs ui-btn-light-border"'
				. ' data-role="crm-duplicate-search-exclusion-restore" data-entity-id="'
				. (int)$item['entityId'] . '" data-entity-type-id="' . $this->entityTypeId
				. '" data-grid-id="' . self::GRID_ID . '_' . $this->entityTypeId . '"'
				. ($item['canRestore'] ? '' : ' disabled') . '>'
				. htmlspecialcharsbx($this->columnNames['RESTORE']) . '</button>',
		], $page['items']));

		$params = ComponentParams::get($this, $additionalParams + [
			'ENABLE_NEXT_PAGE' => $page['hasMore'],
			'SHOW_GRID_SETTINGS_MENU' => false,
		]);
		$firstRow = array_key_first($params['ROWS']);
		if ($firstRow !== null)
		{
			$params['ROWS'][$firstRow]['attrs']['data-crm-exclusion-filter'] = Json::encode((object)$this->effectiveFilter);
		}

		return $params;
	}

	protected function createRows(): Rows
	{
		return new class(new EmptyRowAssembler($this->getVisibleColumnsIds())) extends Rows {
			protected function prepareRow(array $rawValue): array
			{
				$row = parent::prepareRow($rawValue);
				$row['editable'] = $rawValue['CAN_RESTORE'];
				unset($row['data']['CAN_RESTORE']);

				return $row;
			}
		};
	}

	protected function createColumns(): Columns
	{
		return new Columns(new class($this->columnNames) extends DataProvider {
			public function __construct(private readonly array $names)
			{
				parent::__construct();
			}

			public function prepareColumns(): array
			{
				return [
					$this->createColumn('ID')->setType(Type::INT)->setName($this->names['ID'])->setSort('ID')
						->setDefault(true)->setNecessary(true),
					$this->createColumn('TITLE')->setType(Type::HTML)->setName($this->names['TITLE'])->setSort('TITLE')
						->setDefault(true)->setNecessary(true),
					$this->createColumn('RESTORE')->setType(Type::HTML)->setName($this->names['RESTORE'])
						->setDefault(true)->setNecessary(true),
				];
			}
		});
	}

	protected function createPanel(): ?Panel
	{
		return new Panel(new PanelProvider($this->columnNames['RESTORE']));
	}

	protected function createPagination(): ?PageNavigation
	{
		$pagination = (new \Bitrix\Main\Grid\Pagination\PaginationFactory($this, null))->create();
		$pagination->setPageSizes([20, 50, 100]);

		return $pagination;
	}

	private function normalizedFilter(): array
	{
		$fieldFilter = [];
		$id = $this->filterValues['ID'] ?? '';
		if ($id !== '')
		{
			$normalizedId = $this->normalizeEntityId($id);
			if ($normalizedId === null)
			{
				$this->isFilterValid = false;

				return [];
			}
			$fieldFilter['entityId'] = $normalizedId;
		}

		$title = $this->filterValues['TITLE'] ?? '';
		if (is_string($title) && trim($title) !== '')
		{
			$fieldFilter['name'] = mb_substr(trim($title), 0, 255, 'UTF-8');
		}
		if ($fieldFilter !== [])
		{
			return $fieldFilter;
		}

		$search = trim($this->search);
		if ($search === '')
		{
			return [];
		}

		$search = mb_substr(trim($search), 0, 255, 'UTF-8');
		if (preg_match('/^[1-9][0-9]*$/D', $search) === 1)
		{
			$id = (int)$search;
			if ($id > 0 && (string)$id === $search)
			{
				return ['entityId' => $id];
			}
		}

		return ['name' => $search];
	}

	private function normalizeEntityId(mixed $id): ?int
	{
		if (is_int($id))
		{
			return $id > 0 ? $id : null;
		}
		if (!is_string($id) || preg_match('/^[1-9][0-9]*$/D', $id) !== 1)
		{
			return null;
		}
		$normalizedId = (int)$id;

		return $normalizedId > 0 && (string)$normalizedId === $id ? $normalizedId : null;
	}

	private function getSortField(): string
	{
		$sorting = $this->getOptions()->getSorting(['sort' => ['ID' => 'DESC']]);
		$sort = is_array($sorting['sort'] ?? null) ? $sorting['sort'] : [];

		return isset($sort['TITLE']) ? 'name' : 'id';
	}

	private function getSortDirection(): string
	{
		$sorting = $this->getOptions()->getSorting(['sort' => ['ID' => 'DESC']]);
		$sort = is_array($sorting['sort'] ?? null) ? $sorting['sort'] : [];
		$direction = strtoupper((string)($sort['TITLE'] ?? $sort['ID'] ?? 'DESC'));

		return $direction === 'ASC' ? 'asc' : 'desc';
	}
}
