<?php

namespace Bitrix\Crm\Controller;

use Bitrix\Crm\Component\DisableHelpers\OldInvoiceExportContext;
use Bitrix\Crm\Settings\OldInvoiceSunset;
use Bitrix\Main\Error;

final class OldInvoiceExport extends Export
{
	private const COMPONENT_NAME = 'bitrix:crm.invoice.list';

	protected function checkCommonErrors($action): bool
	{
		if (!parent::checkCommonErrors($action))
		{
			return false;
		}

		if (
			!OldInvoiceSunset::isExportOnly()
			|| $this->entityType !== \CCrmOwnerType::InvoiceName
			|| $this->componentName !== self::COMPONENT_NAME
			|| $this->exportType !== self::EXPORT_TYPE_CSV
		)
		{
			$this->addError(new Error('Access denied.'));

			return false;
		}

		return true;
	}

	public function exportAction()
	{
		return OldInvoiceExportContext::run(fn() => parent::exportAction());
	}

	protected function getProgressParameterOptionName(): string
	{
		return parent::getProgressParameterOptionName() . '_old_invoice';
	}
}
