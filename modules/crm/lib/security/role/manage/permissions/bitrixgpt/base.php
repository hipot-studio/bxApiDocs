<?php

namespace Bitrix\Crm\Security\Role\Manage\Permissions\BitrixGpt;

use Bitrix\Crm\Integration\AI\AIManager;
use Bitrix\Crm\Integration\AI\Enum\GlobalSetting;
use Bitrix\Crm\Security\Role\Manage\PermissionAttrPresets;
use Bitrix\Crm\Security\Role\Manage\Permissions\Permission;
use Bitrix\Crm\Security\Role\UIAdapters\AccessRights\ControlMapper\BaseControlMapper;
use Bitrix\Crm\Security\Role\UIAdapters\AccessRights\ControlMapper\Toggler;
use Bitrix\Crm\Service\UserPermissions;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Ui\Public\Services\Copilot\CopilotNameService;

Loc::loadMessages(__FILE__);

abstract class Base extends Permission
{
	public function __construct()
	{
		parent::__construct(PermissionAttrPresets::allowedYesNo());
	}

	public function name(): string
	{
		return (string)Loc::getMessage('CRM_AI_PERMISSION_' . $this->code());
	}

	public function explanation(): ?string
	{
		if (!AIManager::isAvailable() || !AIManager::isAiCallProcessingEnabled())
		{
			Loader::requireModule('ui');

			return Loc::getMessage('CRM_AI_UNAVAILABLE_HINT', [
				'#COPILOT_NAME#' => (new CopilotNameService())->getCopilotName(),
			]);
		}

		$setting = $this->getGlobalSetting();
		if ($setting !== null && !AIManager::isEnabledInGlobalSettings($setting))
		{
			return Loc::getMessage('CRM_AI_PORTAL_DISABLED_HINT');
		}

		return null;
	}

	public function canAssignPermissionToStages(): bool
	{
		return false;
	}

	public function getDefaultAttribute(): ?string
	{
		return UserPermissions::PERMISSION_ALL;
	}

	public function getObserverDefaultAttributeValue(): ?string
	{
		return UserPermissions::PERMISSION_ALL;
	}

	public function getDeputyDefaultAttributeValue(): ?string
	{
		return UserPermissions::PERMISSION_ALL;
	}

	public function getManagerDefaultAttributeValue(): ?string
	{
		return UserPermissions::PERMISSION_ALL;
	}

	protected function createDefaultControlMapper(): BaseControlMapper
	{
		return new Toggler();
	}

	protected function getGlobalSetting(): ?GlobalSetting
	{
		return null;
	}
}
