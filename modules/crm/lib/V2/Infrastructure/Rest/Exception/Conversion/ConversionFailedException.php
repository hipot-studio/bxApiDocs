<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The converter failed before anything was written.
 */
final class ConversionFailedException extends ConversionException
{
	public const REASON = LeadConversionException::CONVERSION_FAILED;
}
