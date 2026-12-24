<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Groups;

use Bitrix\AI\Tuning\Group;
use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\Type;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BitrixInternalMcpServerSwitcher;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BitrixMcpTokenCreatorsItem;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Items\BoxMcpServerSwitcher;
use Bitrix\AiAssistant\McpToken\Service\McpEntryPointAccess;
use Bitrix\AiAssistant\RemoteMcp\Repository\FileRepository;
use Bitrix\AiAssistant\RemoteMcp\Repository\UserRepository;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use CBitrix24NetOAuthInterface;

final class McpIntegrationGroup extends Group
{
	private const CONNECTIONS_SLIDER_URI = '/bitrix/components/bitrix/aiassistant.remote.mcp.server.list/slider.php?direction=bitrix&context=mcp_manager';

	public function __construct()
	{
		parent::__construct(
			'mcp_integration_section',
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_INTEGRATION_GROUP_TITLE'),
		);

		$this->addItem(
			Item::create(
				'bitrix_remote_server_alert',
				[
					'type' => Type::ALERT,
					'title' => Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_INTEGRATION_GROUP_ITEM_ALERT', [
						'[link]' => sprintf(
							'<br><br><a href="%s">',
							\Bitrix\UI\Util::getArticleUrlByCode(26952788),
						),
						'[/link]' => '</a>',
					]),
				]
			)
		);

		// The section carries a single switch, exactly as the cloud one does. A box has no proxied
		// Bitrix24 MCP server, so there the switch of the local server takes that place.
		$this->addItem(
			Feature::getInstance()->isBoxMcpServerAvailable()
				? new BoxMcpServerSwitcher()
				: new BitrixInternalMcpServerSwitcher(),
		);

		if ($this->isTokenCreatorsAudienceVisible())
		{
			$this->addItem(
				new BitrixMcpTokenCreatorsItem(new UserRepository(), new FileRepository()),
			);
		}

		$linkToAllConnections = $this->getLinkToAllConnections();
		if ($linkToAllConnections)
		{
			$isManagedConnection = PortalDetails::isBox() || Feature::getInstance()->isMcpTokenManagementEnabled();
			$this->addItem(
				Item::create(
					'bitrix_remote_server_link_to_connection',
					[
						'type' => Type::BLOCK,
						'title' => $isManagedConnection
							? Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_INTEGRATION_GROUP_ITEM_LINK_TO_CONNECTION')
							: sprintf(
								'<a href="%s" target="_blank">%s</a>',
								$linkToAllConnections,
								Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_GROUPS_MCP_INTEGRATION_GROUP_ITEM_LINK_TO_CONNECTION')
							),
						'additional' => $isManagedConnection ? [
							'connectionUri' => $linkToAllConnections,
							'direction' => 'bitrix',
							'helpUri' => \Bitrix\UI\Util::getArticleUrlByCode(26952788),
						] : [],
					]
				),
			);
		}
	}

	/**
	 * The audience only makes sense while external AI systems may act in the portal at all,
	 * and the whole scoped-token feature stays behind its own flag. A box has no such flag pair
	 * and shows the setting even while the server is off, so the administrator can narrow the
	 * audience before the first token is ever issued.
	 */
	private function isTokenCreatorsAudienceVisible(): bool
	{
		if (PortalDetails::isBox())
		{
			return true;
		}

		return Feature::getInstance()->isMcpTokenScopesEnabled()
			&& Option::get('aiassistant', BitrixInternalMcpServerSwitcher::OPTION_NAME, 'N') === 'Y';
	}

	private function getLinkToAllConnections(): ?string
	{
		// The administrator switch does not hide the box section, only the admission decides.
		if (PortalDetails::isBox())
		{
			return (new McpEntryPointAccess())->canUseLocalTokens((int)CurrentUser::get()->getId())
				? self::CONNECTIONS_SLIDER_URI
				: null;
		}

		if (Feature::getInstance()->isMcpTokenManagementEnabled())
		{
			return self::CONNECTIONS_SLIDER_URI;
		}

		if (Loader::includeModule('socialservices'))
		{
			return CBitrix24NetOAuthInterface::NET_URL;
		}

		return null;
	}
}
