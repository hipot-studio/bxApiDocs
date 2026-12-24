<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Action;

use Bitrix\Main\Grid\Row\Action\BaseAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

/**
 * Add new connection action for MCP server grid
 * Opens connection wizard to create new MCP server connection
 */
class AddConnectionAction extends BaseAction
{
	public static function getId(): ?string
	{
		return 'add_connection';
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACTION_ADD_CONNECTION');
	}

	public function getControl(array $rawFields): ?array
	{
		// This action is available for all server rows
		$serverId = (int)($rawFields['id'] ?? 0);

		if (!$rawFields['authorization'])
		{
			return null;
		}

		$rawFields['authorization'] = null; // No existing authorization when adding new connection
		
		if ($serverId <= 0)
		{
			return null;
		}

		if ($rawFields['availableActions']['isLocked'] ?? false)
		{
			$control = parent::getControl($rawFields);
			if ($control)
			{
				$control['disabled'] = true;
			}
			return $control;
		}

		// Open connection wizard when clicked
		$this->onclick = sprintf(
			'BX.AiAssistant.McpGrid.connect(%s); return false;',
			Json::encode([
				'mcpServerId' => $serverId,
				'authId' => null,
			]),
		);
		
		return parent::getControl($rawFields);
	}
}
