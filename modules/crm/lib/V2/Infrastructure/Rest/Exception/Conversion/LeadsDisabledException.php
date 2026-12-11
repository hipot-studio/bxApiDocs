<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * Leads are turned off in the CRM settings.
 */
final class LeadsDisabledException extends ConversionException
{
	public const REASON = LeadConversionException::LEADS_DISABLED;
}
