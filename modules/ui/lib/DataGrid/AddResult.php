<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Result;

/**
 * The row a source created and where it belongs: the grid shows it on top of its group, of the children of its
 * parent or of the list, and marks one the filter of the page leaves out.
 */
final class AddResult extends Result
{
	private ?Row $row = null;
	private ?bool $matchesFilter = null;
	private ?string $group = null;
	private int|string|null $parentId = null;

	public function setRow(Row $row): self
	{
		$this->row = $row;

		return $this;
	}

	public function getRow(): ?Row
	{
		return $this->row;
	}

	/**
	 * @param bool|null $matchesFilter false for a row the filter and the query of the grid leave out, null for unknown
	 * @param string|null $group the key of its group by the grouping of the query, null for the grid to tell
	 */
	public function setPlacement(?bool $matchesFilter, ?string $group = null, int|string|null $parentId = null): self
	{
		$this->matchesFilter = $matchesFilter;
		$this->group = $group;
		$this->parentId = $parentId;

		return $this;
	}

	public function getPlacement(): array
	{
		return array_filter(
			['matchesFilter' => $this->matchesFilter, 'group' => $this->group, 'parentId' => $this->parentId],
			static fn($value) => $value !== null,
		);
	}
}
