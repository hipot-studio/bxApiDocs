<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The lead lacks the fields required for its final status.
 */
final class LeadRequiredFieldsException extends ConversionException
{
	public const REASON = LeadConversionException::LEAD_REQUIRED_FIELDS;
}
