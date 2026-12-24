<?php

namespace Bitrix\AiAssistant\Integrations\Intranet\Settings;

use Bitrix\AI\Tuning\Group;
use Bitrix\AI\Tuning\GroupCollection;
use Bitrix\AiAssistant\Config\Feature;
use Bitrix\AiAssistant\Facade\PortalDetails;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Groups\McpIntegrationGroup;
use Bitrix\AiAssistant\Integrations\Intranet\Settings\Groups\McpRemoteIntegrationGroup;
use Bitrix\AiAssistant\RemoteMcp\RemoteMcpFeature;
use Bitrix\Intranet\Settings\AbstractSettings;
use Bitrix\Intranet\Settings\SettingsInterface;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\ModuleManager;
use Bitrix\Main\Result;

class McpSetting extends AbstractSettings
{
	public const TYPE = 'aiassistant_mcp';

	public static function isAvailable(): bool
	{
		if (!CurrentUser::get()->isAdmin())
		{
			return false;
		}

		// A box starts with the switch off, so the page must be reachable while it is off -
		// otherwise there is no way to turn the feature on at all.
		if (Feature::getInstance()->isBoxMcpServerAvailable())
		{
			return true;
		}

		return self::hasAvailableGroups()
			&& ModuleManager::isModuleInstalled('bitrix24')
		;
	}

	/**
	 * Whether the page has anything to show at all. Asked by the handler that registers the page:
	 * where remote MCP does not exist as a feature the page keeps only the group of the internal
	 * Bitrix MCP, and without that group too there is nothing left to register.
	 */
	public static function hasAvailableGroups(): bool
	{
		return self::isRemoteGroupAvailable() || self::isInternalGroupAvailable();
	}

	private static function isRemoteGroupAvailable(): bool
	{
		return Feature::getInstance()->isRemoteMCPEnabled()
			&& !RemoteMcpFeature::getInstance()->isFeatureMissingInRegion();
	}

	private static function isInternalGroupAvailable(): bool
	{
		$feature = Feature::getInstance();

		// A box is offered only the local server: while its rollout is closed the section has
		// nothing to show, and the switch of the cloud server does not belong there.
		return PortalDetails::isBox()
			? $feature->isBoxMcpServerAvailable()
			: $feature->isBitrixMCPEnabled()
		;
	}

	public function save(): Result
	{
		$result = new Result();

		foreach ($this->getGroupCollection() as $group)
		{
			foreach ($group->getItems() as $item)
			{
				$code = $item->getCode();
				$value = $this->data[$code] ?? null;

				if (isset($value))
				{
					$item->setValue($value);
					$item->getOnSave()?->activate();
					$item->onSave();
				}
			}
		}

		return $result;
	}

	public function get(): SettingsInterface
	{
		return new static([
			'fields' => $this->getGroupCollection()->toArray(),
		]);
	}

	/**
	 * @return GroupCollection|Group[]
	 */
	private function getGroupCollection(): GroupCollection
	{
		$group = new GroupCollection([]);

		if (self::isRemoteGroupAvailable())
		{
			$group[] = new McpRemoteIntegrationGroup();
		}

		if (self::isInternalGroupAvailable())
		{
			$group[] = new McpIntegrationGroup();
		}

		return $group;
	}
}
