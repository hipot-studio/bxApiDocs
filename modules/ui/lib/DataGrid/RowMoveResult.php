<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Result;

/**
 * The result of a move of rows: the rows it changed, such as the ones that got the value of the column
 * of another group.
 */
final class RowMoveResult extends Result
{
	/** @var Row[] */
	private array $rows = [];

	public function addRow(Row $row): self
	{
		$this->rows[] = $row;

		return $this;
	}

	/**
	 * @return Row[]
	 */
	public function getRows(): array
	{
		return $this->rows;
	}
}
