<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Assembler\Field;

use Bitrix\Main\Grid\Row\FieldAssembler;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Text\HtmlFilter;
use Bitrix\Main\Web\Json;

/**
 * Field assembler for active status using UI Switcher component
 */
class StatusFieldAssembler extends FieldAssembler
{
	protected function prepareRow(array $row): array
	{
		$isActive = $row['data']['authorization']['isActive'] ?? false;
		$serverId = (int)($row['data']['id'] ?? 0);
		$authId = (int)($row['data']['authorization']['id'] ?? 0);
		$authType = $row['data']['authorization']['authType'] ?? '';
		$mcpServerId = (int)($row['data']['authorization']['mcpServerId'] ?? $serverId);

		if (!$isActive)
		{
			$row['data']['isActive'] = '';
			
			return $row;
		}

		$switcherConfig = [
			'checked' => $isActive,
			'disabled' => !($row['data']['availableActions']['canDeactivate'] ?? true),
		];

		$switcherConfigJson = Json::encode($switcherConfig);

		$statusTextActive = Loc::getMessage('AIASSISTANT_MCP_SERVER_STATUS_ACTIVE');
		$statusTextInactive = Loc::getMessage('AIASSISTANT_MCP_SERVER_STATUS_INACTIVE');
		$currentStatusText = $isActive ? $statusTextActive : $statusTextInactive;

		$row['data']['isActive'] = sprintf(
			'<div class="mcp-server-status-wrapper" data-server-id="%d" data-mcp-server-id="%d" data-auth-id="%d" data-auth-type="%s" data-checker-config=\'%s\' data-status-text-active="%s" data-status-text-inactive="%s">
				<div class="mcp-server-status-switcher"></div>
				<span class="mcp-server-status-text">%s</span>
			</div>',
			$serverId,
			$mcpServerId,
			$authId,
			HtmlFilter::encode($authType),
			$switcherConfigJson,
			$statusTextActive,
			$statusTextInactive,
			$currentStatusText,
		);

		return $row;
	}
}

