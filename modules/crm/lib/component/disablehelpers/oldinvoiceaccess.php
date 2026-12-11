<?php

namespace Bitrix\Crm\Component\DisableHelpers;

use Bitrix\Crm\Settings\OldInvoiceSunset;

final class OldInvoiceAccess
{
	private static ?bool $hasInvoices = null;

	public static function shouldCloseUi(): bool
	{
		return OldInvoiceSunset::isExportOnly();
	}

	public static function hasInvoices(): bool
	{
		if (self::$hasInvoices !== null)
		{
			return self::$hasInvoices;
		}

		$result = \CCrmInvoice::GetList(
			[],
			[
				'CHECK_PERMISSIONS' => 'N',
				'=IS_RECURRING' => 'N',
			],
			false,
			['nTopCount' => 1],
			['ID'],
		);

		return self::$hasInvoices = (bool)$result->Fetch();
	}

	public static function getExportUrl(): string
	{
		return SITE_DIR . 'crm/invoice/export/';
	}

	public static function getAjaxError(): array
	{
		return [
			'ERROR_CODE' => 'CRM_OLD_INVOICE_DISABLED',
			'REDIRECT_URL' => self::getExportUrl(),
		];
	}
}
