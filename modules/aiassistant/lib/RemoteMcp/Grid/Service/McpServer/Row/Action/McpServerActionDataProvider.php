<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Action;

use Bitrix\Main\Grid\Row\Action\DataProvider;

/**
 * Action data provider for MCP server grid rows
 */
class McpServerActionDataProvider extends DataProvider
{
	/**
	 * Prepare actions for grid rows
	 */
	public function prepareActions(): array
	{
		return [
			new AddConnectionAction(),
			new EditConnectionAction(),
			new DeactivateAction(),
		];
	}
}

