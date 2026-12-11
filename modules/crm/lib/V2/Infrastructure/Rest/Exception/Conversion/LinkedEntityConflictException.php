<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The lead already has a contact or a company created from it, and the converter links that one instead of
 * the one passed. The details name the parameter and the entity the lead keeps.
 * Or the lead has deals created from it, and none of them can be linked: there are several,
 * or the user may not update the one.
 */
final class LinkedEntityConflictException extends ConversionException
{
	public const REASON = LeadConversionException::LINKED_ENTITY_CONFLICT;

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		return match ($violation->entityTypeId)
		{
			\CCrmOwnerType::Contact => $this->phrase('LEAD_HAS_CONTACT', $language),
			\CCrmOwnerType::Company => $this->phrase('LEAD_HAS_COMPANY', $language),
			\CCrmOwnerType::Deal => $this->phrase('LEAD_HAS_DEALS', $language),
			default => parent::describeViolation($violation, $language),
		};
	}
}
