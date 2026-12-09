<?php

namespace Bitrix\UI\DataGrid;

use Bitrix\Main\Result;

final class UpdateResult extends Result
{
	private ?Row $row = null;

	public function setRow(Row $row): self
	{
		$this->row = $row;

		return $this;
	}

	public function getRow(): ?Row
	{
		return $this->row;
	}
}
