<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The user may not create an entity the lead is converted into. A detail of a deal with the field CATEGORY_ID
 * names the funnel the deal may not be created in; the service passes the name of the funnel as its text.
 * A detail with the stage means the deal may not be created in it, with the responsible - the user may create
 * only own entities; a detail without a field means the entity may not be created at all.
 */
final class TargetCreateAccessDeniedException extends ConversionException
{
	public const REASON = LeadConversionException::TARGET_CREATE_ACCESS_DENIED;

	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;

	private const CATEGORY_FIELD = 'CATEGORY_ID';

	private const STAGE_FIELD = 'STAGE_ID';

	private const ASSIGNED_FIELD = 'ASSIGNED_BY_ID';

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		if ($violation->entityTypeId === \CCrmOwnerType::Deal && $violation->field === self::CATEGORY_FIELD)
		{
			return $this->phrase('DEAL_CATEGORY_ADD_DENIED', $language, ['#CATEGORY_NAME#' => $violation->message]);
		}
		if ($violation->entityTypeId === \CCrmOwnerType::Deal && $violation->field === self::STAGE_FIELD)
		{
			return $this->phrase('DEAL_STAGE_ADD_DENIED', $language);
		}
		if ($violation->field === self::ASSIGNED_FIELD)
		{
			return $this->phrase('ONLY_OWN_ADD_ALLOWED', $language);
		}

		return match ($violation->entityTypeId)
		{
			\CCrmOwnerType::Deal => $this->phrase('DEAL_ADD_DENIED', $language),
			\CCrmOwnerType::Contact => $this->phrase('CONTACT_ADD_DENIED', $language),
			\CCrmOwnerType::Company => $this->phrase('COMPANY_ADD_DENIED', $language),
			default => parent::describeViolation($violation, $language),
		};
	}
}
