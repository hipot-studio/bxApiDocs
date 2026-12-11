<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Component\RequisitePreset\Grid;

use Bitrix\Main\Grid;

final class PresetGrid extends Grid\Grid
{
	public const ID = 'CRM_REQUISITE_PRESET_LIST_V1';
	private const SORT_FIELDS = ['ID', 'NAME', 'ACTIVE', 'SORT', 'COUNTRY_ID'];

	public function getOrmOrder(): array
	{
		$order = [];
		$sorting = $this->getOptions()->getSorting(['sort' => $this->getDefaultSorting()]);
		foreach ($sorting['sort'] as $field => $direction)
		{
			$field = (string)$field;
			$direction = strtoupper((string)$direction);
			if (in_array($field, self::SORT_FIELDS, true) && in_array($direction, ['ASC', 'DESC'], true))
			{
				$order[$field] = $direction;
			}
		}
		if ($order === [])
		{
			return $this->getDefaultSorting();
		}
		$order['ID'] ??= 'ASC';

		return $order;
	}

	protected function getDefaultSorting(): array
	{
		return ['SORT' => 'ASC', 'ID' => 'ASC'];
	}

	protected function createColumns(): Grid\Column\Columns
	{
		return new Grid\Column\Columns(new Column\PresetDataProvider());
	}

	protected function createRows(): Grid\Row\Rows
	{
		return new Grid\Row\Rows(
			new Row\PresetRowAssembler($this->getVisibleColumnsIds()),
			new Row\Action\PresetDataProvider($this->getSettings()),
		);
	}

	protected function createPanel(): Grid\Panel\Panel
	{
		$editableColumns = array_intersect(['NAME', 'ACTIVE', 'SORT'], $this->getVisibleColumnsIds());

		return new Grid\Panel\Panel(
			new Panel\Action\PresetDataProvider($this->getSettings(), $editableColumns !== []),
		);
	}
}
