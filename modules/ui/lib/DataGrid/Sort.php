<?php

namespace Bitrix\UI\DataGrid;

final class Sort
{
	public function __construct(
		public readonly string $fieldId,
		public readonly SortDirection $direction,
	)
	{
	}
}
