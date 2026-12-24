<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings\Items;

use Bitrix\AI\Tuning\Item;
use Bitrix\AI\Tuning\OnSave;
use Bitrix\AI\Tuning\Type;
use Bitrix\AiAssistant\McpToken\Service\PortalMcpEndpoint;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;

/**
 * The administrator switch of the box MCP server, default off. It is also the emergency stop:
 * turning it off closes the protocol endpoint and token issuing at once, while already issued
 * tokens stay in place and start working again once it is turned back on.
 */
class BoxMcpServerSwitcher extends Item
{
	public function __construct()
	{
		$optionName = 'box_mcp_server_enabled';

		parent::__construct(
			$optionName,
			Loc::getMessage('AI_INTEGRATION_INTRANET_SETTINGS_ITEMS_BOX_MCP_SERVER_TITLE'),
			Type::BOOLEAN,
			$this->hintsHeader(),
		);

		$this->setValue(
			Option::get('aiassistant', $optionName, 'N') === 'Y',
		);

		$onSave = new OnSave(
			function () use ($optionName): void {
				$newValue = $this->getValue() ? 'Y' : 'N';
				$changed = Option::get('aiassistant', $optionName, 'N') !== $newValue;

				Option::set('aiassistant', $optionName, $newValue);

				if ($changed)
				{
					$this->clearMenuCache();
				}
			},
		);
		$this->setOnSave($onSave);
	}

	private function hintsHeader(): ?string
	{
		$hints = $this->setupHints();

		return $hints === [] ? null : implode(' ', $hints);
	}

	/**
	 * @return string[]
	 */
	protected function setupHints(): array
	{
		$request = Context::getCurrent()?->getRequest();

		return PortalMcpEndpoint::getSetupHints($request?->isHttps() ?? false);
	}

	protected function clearMenuCache(): void
	{
		global $CACHE_MANAGER;

		// ClearByTag is a no-op without BX_COMP_MANAGED_CACHE; CleanDir and the component
		// cache work regardless, see CollaborationWebMenuFlag::clearMenuCache().
		$CACHE_MANAGER->ClearByTag('bitrix24_left_menu');
		$CACHE_MANAGER->CleanDir('menu');
		\CBitrixComponent::clearComponentCache('bitrix:menu');
	}
}
