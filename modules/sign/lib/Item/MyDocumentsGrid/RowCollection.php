<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Sign\Item\Collection;

/**
 * @extends Collection<GridRow>
 */
class RowCollection extends Collection
{
	public function getItemClassName(): string
	{
		return GridRow::class;
	}
}
