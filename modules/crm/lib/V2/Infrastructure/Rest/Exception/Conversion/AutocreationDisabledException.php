<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The conversion settings do not let entities be created automatically.
 */
final class AutocreationDisabledException extends ConversionException
{
	public const REASON = LeadConversionException::AUTOCREATION_DISABLED;
}
