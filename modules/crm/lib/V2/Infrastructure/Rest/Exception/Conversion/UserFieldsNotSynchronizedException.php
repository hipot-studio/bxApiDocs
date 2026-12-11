<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The entities to create lack user fields of the lead and the call did not say whether to create them.
 * A detail names the user field of the lead and the entity that lacks it.
 */
final class UserFieldsNotSynchronizedException extends ConversionException
{
	public const REASON = LeadConversionException::USER_FIELDS_NOT_SYNCHRONIZED;

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		if ($violation->message !== '')
		{
			return $violation->message;
		}

		return match ($violation->entityTypeId)
		{
			\CCrmOwnerType::Deal => $this->phrase('USER_FIELD_MISSING_IN_DEAL', $language),
			\CCrmOwnerType::Contact => $this->phrase('USER_FIELD_MISSING_IN_CONTACT', $language),
			\CCrmOwnerType::Company => $this->phrase('USER_FIELD_MISSING_IN_COMPANY', $language),
			default => parent::describeViolation($violation, $language),
		};
	}
}
