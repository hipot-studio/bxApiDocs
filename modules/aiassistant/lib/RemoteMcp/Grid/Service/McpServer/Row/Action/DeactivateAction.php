<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Action;

use Bitrix\Main\Grid\Row\Action\BaseAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;

/**
 * Deactivate action for MCP server
 * 
 * Permission Logic (must match backend PermissionService):
 * - Regular user: Can deactivate only own connections
 * - Administrator: Can deactivate any connections
 * 
 * This action checks 'availableActions.canDeactivate' flag from grid data
 * which is calculated by PermissionService on backend.
 */
class DeactivateAction extends BaseAction
{
	public static function getId(): ?string
	{
		return 'deactivate';
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACTION_DEACTIVATE');
	}

	public function getControl(array $rawFields): ?array
	{
		$availableActions = $rawFields['availableActions'] ?? [];
		$authId = (int)($rawFields['authorization']['id'] ?? 0);
		$serverId = (int)($rawFields['id'] ?? 0);
		$authType = ($rawFields['authorization']['authType'] ?? '');
		$mcpServerName = ($rawFields['name'] ?? '');
		$accountName = ($rawFields['authorization']['name'] ?? '');
		
		if (!$authId)
		{
			return null;
		}

		// Check if user has permission to deactivate
		$canDeactivate = $availableActions['canDeactivate'] ?? false;
		if (!$canDeactivate)
		{
			// Return disabled action with tooltip
			$control = parent::getControl($rawFields);
			if ($control)
			{
				$control['disabled'] = true;
				$control['title'] = Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACTION_NO_PERMISSION');
			}

			return $control;
		}

		// Open connection wizard when clicked
		$this->onclick = sprintf(
			'BX.AiAssistant.McpGrid.deactivateConnection(%s); return false;',
			Json::encode([
				'mcpServerId' => $serverId,
				'authId' => $authId,
				'authType' => HtmlFilter::encode($authType),
				'mcpServerName' => HtmlFilter::encode($mcpServerName),
				'accountName' => HtmlFilter::encode($accountName),
			]),
		);
		
		return parent::getControl($rawFields);
	}
}
