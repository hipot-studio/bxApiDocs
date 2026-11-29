<?php

namespace Bitrix\Sign\Item\MyDocumentsGrid;

use Bitrix\Sign\Contract;

interface GridRow extends Contract\Item
{
	public function getGridId(): string;

	public function isBulkSelectable(): bool;
}
