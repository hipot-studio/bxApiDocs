<?php

namespace Bitrix\UI\DataGrid;

/**
 * A group of columns in the column settings of the grid.
 */
final class ColumnSection
{
	public function __construct(
		public readonly string $id,
		public readonly string $title,
	)
	{
	}

	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'title' => $this->title,
		];
	}
}
