<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Column;

use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class McpTokenDataProvider extends DataProvider
{
	public const SORTABLE_FIELDS = ['TITLE', 'USER_ID', 'CREATED_AT', 'LAST_ACTIVITY_AT', 'EXPIRES_AT'];

	public function prepareColumns(): array
	{
		$columns = [];
		foreach (['TITLE', 'SCOPES', 'USER_ID', 'EXPIRES_AT', 'LAST_ACTIVITY_AT', 'CREATED_AT'] as $id)
		{
			$columns[] = $this->createColumn($id)
				->setName((string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_COLUMN_' . $id))
				->setType('custom')
				->setSort(in_array($id, self::SORTABLE_FIELDS, true) ? $id : null)
				->setDefault(true)
			;
		}

		return $columns;
	}
}
