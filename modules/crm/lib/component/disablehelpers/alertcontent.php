<?php

namespace Bitrix\Crm\Component\DisableHelpers;

/**
 * Must correspond to one of the cases in DisableAlert.#getContentByClassName
 */
enum AlertContent: string
{
	case OLD_ENTITY_DISABLE = 'old-entity-disable';
	case OLD_INVOICE_WARNING = 'old-invoice-warning';
	case OLD_INVOICE_EXPORT_ONLY_WARNING = 'old-invoice-export-only-warning';
	case OLD_INVOICE_READONLY = 'old-invoice-readonly';
}
