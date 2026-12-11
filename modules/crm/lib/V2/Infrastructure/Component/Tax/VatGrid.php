<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\Tax;

use Bitrix\Crm\V2\Infrastructure\Component\Tax\Column\VatDataProvider;
use Bitrix\Crm\V2\Infrastructure\Component\Tax\Panel\Action\VatDataProvider as VatPanelDataProvider;
use Bitrix\Crm\V2\Infrastructure\Component\Tax\Row\VatRowAssembler;
use Bitrix\Crm\V2\Infrastructure\Component\Tax\Row\Action\VatActionDataProvider;
use Bitrix\Crm\V2\Public\Provider\Tax\VatGridProvider;
use Bitrix\Main\Grid\Column\Columns;
use Bitrix\Main\Grid\Component\ComponentParams;
use Bitrix\Main\Grid\Grid;
use Bitrix\Main\Grid\Pagination\PaginationFactory;
use Bitrix\Main\Grid\Panel\Panel;
use Bitrix\Main\Grid\Row\Rows;
use Bitrix\Main\Grid\Settings;
use Bitrix\Main\UI\PageNavigation;

final class VatGrid extends Grid
{
	public const GRID_ID = 'CRM_SETTINGS_HUB_VAT_GRID';

	private const DEFAULT_ORDER = ['SORT' => 'DESC', 'ID' => 'ASC'];
	private const ALLOWED_ORDER = ['ID', 'NAME', 'RATE', 'ACTIVE', 'SORT'];

	public function __construct(
		Settings $settings,
		private readonly string $listUrl,
		private readonly string $emptyRateLabel,
		private readonly array $columnNames = [],
		private readonly ?VatGridProvider $provider = null,
	)
	{
		parent::__construct($settings);
	}

	public function getComponentParams(array $additionalParams = []): array
	{
		$pagination = $this->getPagination();
		$count = $this->getProvider()->getCount();
		$pagination->setRecordCount($count);
		$pagination->setCurrentPage(min($pagination->getCurrentPage(), max(1, $pagination->getPageCount())));
		$this->setRawRows($this->getProvider()->getPage(
			$this->getOrmOrder(),
			$pagination->getLimit(),
			$pagination->getOffset(),
		));

		return ComponentParams::get($this, $additionalParams);
	}

	public function getOrmOrder(): array
	{
		$sorting = $this->getOptions()->getSorting(['sort' => self::DEFAULT_ORDER]);
		$requested = is_array($sorting['sort'] ?? null) ? $sorting['sort'] : [];
		$order = [];
		foreach ($requested as $field => $direction)
		{
			$field = $field === 'C_SORT' ? 'SORT' : $field;
			$direction = strtoupper((string)$direction);
			if (!in_array($field, self::ALLOWED_ORDER, true) || !in_array($direction, ['ASC', 'DESC'], true))
			{
				continue;
			}
			if ($field === 'RATE')
			{
				$order['EXCLUDE_VAT'] = $direction === 'DESC' ? 'ASC' : 'DESC';
			}
			$order[$field] = $direction;
		}
		if ($order === [])
		{
			$order = self::DEFAULT_ORDER;
		}
		$order['ID'] ??= 'ASC';

		return $order;
	}

	protected function createColumns(): Columns
	{
		return new Columns(new VatDataProvider($this->columnNames));
	}

	protected function createRows(): Rows
	{
		return new Rows(
			new VatRowAssembler($this->getVisibleColumnsIds(), $this->listUrl, $this->emptyRateLabel),
			new VatActionDataProvider($this->getSettings()),
		);
	}

	protected function createPanel(): ?Panel
	{
		return new Panel(new VatPanelDataProvider($this->getSettings()));
	}

	protected function createPagination(): ?PageNavigation
	{
		return (new PaginationFactory($this, null))->create();
	}

	private function getProvider(): VatGridProvider
	{
		return $this->provider ?? new VatGridProvider();
	}
}
