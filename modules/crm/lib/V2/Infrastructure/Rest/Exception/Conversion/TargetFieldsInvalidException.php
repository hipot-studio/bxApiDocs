<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The fields of the entities to create are missing or invalid.
 */
final class TargetFieldsInvalidException extends ConversionException
{
	public const REASON = LeadConversionException::TARGET_FIELDS_INVALID;

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		if (
			$violation->message === ''
			&& $violation->entityTypeId === \CCrmOwnerType::Deal
			&& $violation->field === 'STAGE_ID'
		)
		{
			return $this->phrase('DEAL_STAGE_NOT_IN_CATEGORY', $language);
		}

		return parent::describeViolation($violation, $language);
	}
}
