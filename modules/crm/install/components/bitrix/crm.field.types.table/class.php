<?php

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Router\Page\UserField\Context;
use Bitrix\Crm\Service\UserPermissions\ConfigurationCallSite;
use Bitrix\Crm\Service\UserPermissions\ConfigurationScope;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

final class CrmFieldTypesTableComponent extends CBitrixComponent
{
	public function executeComponent()
	{
		global $APPLICATION;

		if (!Loader::includeModule('crm'))
		{
			ShowError(Loc::getMessage('CRM_FIELD_TYPES_TABLE_MODULE_NOT_INSTALLED'));

			return;
		}

		$configuration = Container::getInstance()->getUserPermissions()->configuration();
		$crmScope = ConfigurationScope::ofCrm();
		if (
			!$configuration->canManageFields(ConfigurationCallSite::FieldsListComponent, $crmScope)
			&& !$configuration->canDeleteFields(ConfigurationCallSite::FieldsListComponent, $crmScope)
		)
		{
			ShowError(Loc::getMessage('CRM_FIELD_TYPES_TABLE_PERMISSION_DENIED'));

			return;
		}

		$router = Container::getInstance()->getRouter();
		$APPLICATION->SetTitle(Loc::getMessage('CRM_FIELD_TYPES_TABLE_TITLE'));
		$this->arResult['rows'] = [];
		$entityTypes = \CCrmFields::GetEntityTypes();
		foreach (['CRM_LEAD', 'CRM_CONTACT', 'CRM_COMPANY', 'CRM_DEAL', 'CRM_QUOTE', 'ORDER'] as $ownerId)
		{
			if ($ownerId === 'ORDER' && (
				!Loader::includeModule('sale')
				|| !\CCrmSaleHelper::isWithOrdersMode()
				|| Container::getInstance()->getFactory(\CCrmOwnerType::Order) === null
			))
			{
				continue;
			}

			$entity = $entityTypes[$ownerId] ?? null;
			if ($entity === null)
			{
				continue;
			}

			$entityId = (string)$entity['ID'];
			$entityTypeId = (int)\CCrmOwnerType::ResolveIDByUFEntityID($entityId);
			if (Context::resolveEntityId($entityTypeId) !== $entityId)
			{
				continue;
			}

			$scope = ConfigurationScope::ofUserFieldEntityId($entityId);
			$canManage = $configuration->canManageFields(ConfigurationCallSite::UserFieldAccess, $scope);
			$canDelete = $configuration->canDeleteFields(ConfigurationCallSite::UserFieldAccess, $scope);
			if (!$canManage && !$canDelete)
			{
				continue;
			}

			$listUrl = $router->getUserFieldListUrl($entityTypeId);
			$addUrl = $canManage ? $router->getUserFieldEditUrl($entityTypeId, 0) : null;
			if ($listUrl === null || ($canManage && $addUrl === null))
			{
				continue;
			}

			$this->arResult['rows'][] = [
				'entityTypeId' => $entityTypeId,
				'entityId' => $entityId,
				'name' => (string)$entity['NAME'],
				'description' => (string)$entity['DESC'],
				'listUrl' => $listUrl->getUri(),
				'addUrl' => $addUrl?->getUri(),
			];
		}

		$this->includeComponentTemplate();
	}
}
