<?php

namespace Bitrix\BIConnector\Internal\Grid\RowRule\Row\Assembler\Field;

use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Localization\Loc;

/**
 * "In use" with the number of cells that refer to the rule; the roles of the cells are not shown here.
 */
final class IsUsedFieldAssembler extends FieldAssembler
{
	protected function prepareRow(array $row): array
	{
		$row['columns'] ??= [];
		foreach ($this->getColumnIds() as $columnId)
		{
			$isUsed = (bool)($row['data'][$columnId] ?? false);
			$count = (int)($row['data']['USAGE_COUNT'] ?? 0);
			$text = $isUsed && $count > 0
				? Loc::getMessage('BICONNECTOR_ROW_RULE_GRID_IS_USED_COUNT', ['#CELL_COUNT#' => $count])
				: Loc::getMessage($isUsed ? 'BICONNECTOR_ROW_RULE_GRID_IS_USED_YES' : 'BICONNECTOR_ROW_RULE_GRID_IS_USED_NO')
			;
			$row['columns'][$columnId] = htmlspecialcharsbx((string)$text);
		}

		return $row;
	}
}
