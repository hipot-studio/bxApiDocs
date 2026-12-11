<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The lead is already converted; the details list the entities it was converted into.
 */
final class LeadAlreadyConvertedException extends ConversionException
{
	public const REASON = LeadConversionException::LEAD_ALREADY_CONVERTED;
}
