<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The lead cannot be converted into a requested entity: a lead of a returning customer becomes only a deal.
 * A detail names the parameter that asked for the entity; one without an entity means nothing is left to convert.
 */
final class TargetNotSupportedException extends ConversionException
{
	public const REASON = LeadConversionException::TARGET_NOT_SUPPORTED;

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		return match ($violation->entityTypeId)
		{
			\CCrmOwnerType::Contact => $this->phrase('CONTACT_NOT_SUPPORTED', $language),
			\CCrmOwnerType::Company => $this->phrase('COMPANY_NOT_SUPPORTED', $language),
			default => $this->phrase('NO_TARGETS', $language),
		};
	}
}
