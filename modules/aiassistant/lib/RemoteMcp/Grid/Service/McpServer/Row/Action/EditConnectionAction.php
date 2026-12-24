<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Grid\Service\McpServer\Row\Action;

use Bitrix\Main\Grid\Row\Action\BaseAction;
use Bitrix\Main\HttpRequest;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Bitrix\Main\Web\Json;

class EditConnectionAction extends BaseAction
{
	public static function getId(): ?string
	{
		return 'edit_connection';
	}

	public function processRequest(HttpRequest $request): ?Result
	{
		return null;
	}

	protected function getText(): string
	{
		return Loc::getMessage('AIASSISTANT_MCP_SERVER_GRID_ACTION_EDIT_CONNECTION');
	}

	public function getControl(array $rawFields): ?array
	{
		$availableActions = $rawFields['availableActions'] ?? [];
		$authId = (int)($rawFields['authorization']['id'] ?? 0);
		$serverId = (int)($rawFields['id'] ?? 0);
		$authType = ($rawFields['authorization']['authType'] ?? '');

		if (!$authId)
		{
			return null;
		}

		$canEdit = $availableActions['canEdit'] ?? false;
		if (!$canEdit)
		{
			return null;
		}

		// Open connection wizard when clicked
		$this->onclick = sprintf(
			'BX.AiAssistant.McpGrid.connect(%s); return false;',
			Json::encode([
				'mcpServerId' => $serverId,
				'authId' => $authId,
				'authType' => $authType,
			]),
		);

		return parent::getControl($rawFields);
	}
}
