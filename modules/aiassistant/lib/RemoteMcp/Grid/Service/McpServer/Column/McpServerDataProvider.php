<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Column;

use Bitrix\Main\Grid\Column\DataProvider;
use Bitrix\Main\Localization\Loc;

/**
 * Column data provider for MCP server grid
 */
class McpServerDataProvider extends DataProvider
{
	/**
	 * Prepare columns configuration
	 */
	public function prepareColumns(): array
	{
		return [
			$this->createColumn('name')
				->setName(Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_COLUMN_NAME'))
				->setType('custom')
				->setDefault(true),

			$this->createColumn('accessTo')
				->setName(Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_COLUMN_ACCESS_TO'))
				->setType('custom')
				->setDefault(true),

			$this->createColumn('connectedBy')
				->setName(Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_COLUMN_CONNECTED_BY'))
				->setType('custom')
				->setDefault(true),

			$this->createColumn('action')
				->setName(Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_COLUMN_ACTION'))
				->setType('custom')
				->setResizeable(false)
				->setDefault(true),

		];
	}
}
