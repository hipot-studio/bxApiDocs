<?php

namespace Bitrix\Crm\Item;

use Bitrix\Crm\Settings\InvoiceSettings;
use Bitrix\Crm\V2\Internal\Service\SystemField\LegacyRowConcealment;
use Bitrix\Main\Localization\Loc;

/**
 * @method string|null getAccountNumber()
 * @method SmartInvoice setAccountNumber(string $accountNumber)
 */
class SmartInvoice extends Dynamic
{
	public const FIELD_NAME_ACCOUNT_NUMBER = 'ACCOUNT_NUMBER';

	public function getTitle(): ?string
	{
		// this is necessary to avoid \Bitrix\Crm\Model\Dynamic\Item::getTitle() behavior
		return $this->entityObject->sysGetValue(static::FIELD_NAME_TITLE);
	}

	/**
	 * The number and the date of the heading are values of the fields of the invoice: a part closed to the one
	 * the hit is served to is left out, and with both closed the heading is the one without the number.
	 */
	public function getTitlePlaceholder(): ?string
	{
		$isNumberUsed = InvoiceSettings::getCurrent()->isUseNumberInTitlePlaceholder();
		$concealment = new LegacyRowConcealment();
		$isNumberClosed = $isNumberUsed && $concealment->isClosedInHeading(
			$this->getEntityTypeId(),
			$this->getCategoryId(),
			static::FIELD_NAME_ACCOUNT_NUMBER,
		);
		$isDateClosed = $isNumberUsed && $concealment->isClosedInHeading(
			$this->getEntityTypeId(),
			$this->getCategoryId(),
			static::FIELD_NAME_BEGIN_DATE,
		);

		if (!$isNumberUsed || ($isNumberClosed && $isDateClosed))
		{
			$id = $this->getId();

			return Loc::getMessage('CRM_SMART_INVOICE_TITLE_PLACEHOLDER', [
				'#ID#' => ($id > 0) ? $id : '',
			]);
		}

		if ($isDateClosed)
		{
			return Loc::getMessage('CRM_SMART_INVOICE_TITLE_WITHOUT_DATE', [
				'#NUMBER#' => $this->getAccountNumber(),
			]);
		}

		$beginDate = $this->getBegindate();
		if ($isNumberClosed)
		{
			return Loc::getMessage('CRM_SMART_INVOICE_TITLE_WITHOUT_NUMBER', [
				'#BEGINDATE#' => $beginDate ?? '-',
			]);
		}

		return Loc::getMessage('CRM_SMART_INVOICE_TITLE', [
			'#NUMBER#' => $this->getAccountNumber(),
			'#BEGINDATE#' => $beginDate ?? '-',
		]);
	}
}
