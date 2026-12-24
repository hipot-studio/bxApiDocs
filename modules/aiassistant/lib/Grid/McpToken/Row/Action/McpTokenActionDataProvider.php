<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Grid\McpToken\Row\Action;

use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Grid\McpToken\Provider\McpTokenGridProvider;
use Bitrix\AiAssistant\McpToken\Service\McpEntryPointAccess;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Intranet\Util;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Grid\Row\Action\DataProvider;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;

Loc::loadMessages(__FILE__);

final class McpTokenActionDataProvider extends DataProvider
{
	private ?bool $canIssueToken = null;

	public static function canIssueToken(): bool
	{
		$userId = (int)CurrentUser::get()->getId();
		if (PortalDetails::isBox())
		{
			return (new McpEntryPointAccess())->canIssueLocalTokens($userId);
		}

		return self::canOpenTokenIssue()
			&& Option::get('aiassistant', 'enable_bitrix_internal_mcp_server', 'N') === 'Y'
			&& RemoteMcpFeature::getInstance()->isBitrixMcpAvailableByTariff()
		;
	}

	/**
	 * The cloud issue button stays visible without the internal server and the tariff:
	 * the first is shown as a disabled hint, the second is refused by the server with its own text.
	 */
	public static function canOpenTokenIssue(): bool
	{
		$userId = (int)CurrentUser::get()->getId();
		$feature = Feature::getInstance();

		return $userId > 0
			&& $feature->isMcpTokenManagementEnabled()
			&& $feature->isBitrixMCPEnabled()
			&& $feature->isMcpTokenScopesEnabled()
			&& Loader::includeModule('intranet')
			&& Util::isIntranetUser($userId)
			&& RemoteMcpFeature::getInstance()->isTokenCreator($userId)
		;
	}

	public function prepareActions(): array
	{
		// The controls call the token controller through the existing JS extension.
		return [];
	}

	public function prepareControls(array $rawFields): array
	{
		$userId = (int)CurrentUser::get()->getId();
		if ($userId <= 0)
		{
			return [];
		}

		// A box connection stays revocable behind every switch of ALG-04.
		if (!PortalDetails::isBox())
		{
			$feature = Feature::getInstance();
			if (!$feature->isMcpTokenManagementEnabled() || !$feature->isBitrixMCPEnabled())
			{
				return [];
			}
		}

		$isOwner = (int)$rawFields['USER_ID'] === $userId;
		if ($rawFields['IS_EXPIRED'])
		{
			if (!$isOwner || !($this->canIssueToken ??= self::canIssueToken()))
			{
				return [];
			}

			return [[
				'text' => (string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_ACTION_CREATE'),
				'className' => 'aiassistant-mcp-token-menu-create ui-icon-set__scope',
				'onclick' => 'BX.AiAssistant.McpGrid.createTokenConnection(' . Json::encode([
					'title' => $rawFields['TITLE'],
					'scopes' => $rawFields['SCOPES'],
				]) . ');',
				'dataset' => ['testid' => 'aiassistant-mcp-token-create'],
			]];
		}

		if (!$isOwner && !McpTokenGridProvider::isCurrentUserAdmin())
		{
			return [];
		}

		return [[
			'text' => (string)Loc::getMessage('AIASSISTANT_MCP_TOKEN_GRID_ACTION_REVOKE'),
			'className' => 'aiassistant-mcp-token-menu-revoke ui-icon-set__scope',
			'onclick' => 'BX.AiAssistant.McpGrid.revokeTokenConnection(' . Json::encode([
				'id' => (int)$rawFields['ID'],
				'title' => $rawFields['TITLE'],
				'gridId' => $this->getSettings()->getId(),
			]) . ');',
			'dataset' => ['testid' => 'aiassistant-mcp-token-revoke'],
		]];
	}
}
