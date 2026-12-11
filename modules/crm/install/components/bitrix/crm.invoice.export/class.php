<?php

use Bitrix\Crm\Component\DisableHelpers\OldInvoiceAccess;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Restriction\RestrictionManager;
use Bitrix\Main\Component\ParameterSigner;
use Bitrix\Main\Loader;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true)
{
	die();
}

class CrmInvoiceExport extends CBitrixComponent
{
	public function executeComponent(): ?array
	{
		if (
			!Loader::includeModule('crm')
			|| !RestrictionManager::getInvoicesRestriction()->hasPermission()
			|| !OldInvoiceAccess::shouldCloseUi()
			|| !OldInvoiceAccess::hasInvoices()
		)
		{
			return null;
		}

		$permissions = Container::getInstance()->getUserPermissions()->entityType();
		if (!$permissions->canReadItems(CCrmOwnerType::Invoice))
		{
			return null;
		}

		$canExport = $permissions->canExportItems(CCrmOwnerType::Invoice);
		$exportableCount = $canExport ? null : 0;
		if ($canExport)
		{
			$count = \CCrmInvoice::GetList(
				[],
				['=IS_RECURRING' => 'N', 'PERMISSION' => 'EXPORT'],
				[],
			);
			$exportableCount = is_numeric($count) ? (int)$count : null;
		}

		$this->arResult = [
			'canExport' => $canExport,
			'exportableCount' => $exportableCount,
			'processParams' => $canExport ? $this->getProcessParams() : null,
			'helpdeskCode' => '14795982',
			'smartInvoiceUrl' => (string)Container::getInstance()->getRouter()
				->getItemListUrlInCurrentView(CCrmOwnerType::SmartInvoice),
		];

		$this->includeComponentTemplate();

		return $this->arResult;
	}

	private function getProcessParams(): array
	{
		$componentName = 'bitrix:crm.invoice.list';
		$componentParams = [
			'IS_RECURRING' => 'N',
			'NAVIGATION_CONTEXT_ID' => CCrmOwnerType::InvoiceName,
		];
		$signedParameters = method_exists(\Bitrix\Crm\Controller\OldInvoiceExport::class, 'signExportParameters')
			? \Bitrix\Crm\Controller\OldInvoiceExport::signExportParameters($componentName, $componentParams)
			: ParameterSigner::signParameters($componentName, $componentParams);

		return [
			'id' => 'EXPORT_OLD_INVOICE_CSV',
			'controller' => 'bitrix:crm.api.oldinvoiceexport',
			'queue' => [
				['action' => 'dispatcher'],
			],
			'params' => [
				'SITE_ID' => SITE_ID,
				'ENTITY_TYPE' => CCrmOwnerType::InvoiceName,
				'EXPORT_TYPE' => 'csv',
				'COMPONENT_NAME' => $componentName,
				'signedParameters' => $signedParameters,
			],
		];
	}
}
