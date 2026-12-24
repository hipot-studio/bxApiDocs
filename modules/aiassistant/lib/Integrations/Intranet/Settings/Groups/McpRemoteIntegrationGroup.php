<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Groups;

use Bitrix\AI\Tuning\Group;
use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\Type;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BitrixRemoteMcpManagersItem;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BitrixRemoteMcpServerSwitcher;
use Bitrix\AiAssistant\RemoteMcp\Repository\FileRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\UserRepository;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

final class McpRemoteIntegrationGroup extends Group
{
	public function __construct()
	{
		parent::__construct(
			'mcp_remote_integration_section',
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_REMOTE_INTEGRATION_GROUP_TITLE'),
		);

		$alertCode = 'AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_REMOTE_INTEGRATION_GROUP_ITEM_ALERT';
		$alertReplacements = [
			'[link]' => sprintf(
				'<br><br><a href="%s">',
				\Bitrix\UI\Util::getArticleUrlByCode(26999176),
			),
			'[/link]' => '</a>',
		];
		if (Feature::getInstance()->isBitrixGptV2Available())
		{
			$alertCode .= '_BITRIX_GPT';
			$alertReplacements['#COPILOT_NAME#'] = (new CopilotNameService())->getCopilotName();
		}
		$this->addItem(
			Item::create(
				'bitrix_remote_server_alert',
				[
					'type' => Type::ALERT,
					'title' => Loc::getMessage($alertCode, $alertReplacements),
				]
			)
		);
		$this->addItem(
			new BitrixRemoteMcpServerSwitcher(),
		);
		$this->addItem(
			new BitrixRemoteMcpManagersItem(new UserRepository(), new FileRepository()),
		);

		$linkToAllConnections = $this->getLinkToAllConnections();
		if ($linkToAllConnections)
		{
			$this->addItem(
				Item::create(
					'bitrix_remote_server_link_to_connection',
					[
						'type' => Type::BLOCK,
						'title' => Feature::getInstance()->isMcpTokenManagementEnabled()
							? Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_REMOTE_INTEGRATION_GROUP_ITEM_LINK_TO_CONNECTION')
							: sprintf(
								'<a href="javascript:void(0)" onclick="%s">%s</a>',
								$linkToAllConnections,
								Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_REMOTE_INTEGRATION_GROUP_ITEM_LINK_TO_CONNECTION')
							),
						'additional' => Feature::getInstance()->isMcpTokenManagementEnabled() ? [
							'connectionUri' => $linkToAllConnections,
							'direction' => 'external',
							'helpUri' => \Bitrix\UI\Util::getArticleUrlByCode(26999176),
						] : [],
					]
				),
			);
		}
	}

	private function getLinkToAllConnections(): ?string
	{
		if (Feature::getInstance()->isMcpTokenManagementEnabled())
		{
			return '/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/slider.php?direction=external&context=mcp_manager';
		}

		return "BX.SidePanel.Instance.open('/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/slider.php?context=mcp_manager', { cacheable: false });";
	}
}
