<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\FieldViolation;
use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The user may not read or update the lead; the field of the detail names the action: read or update.
 */
final class LeadAccessDeniedException extends ConversionException
{
	public const REASON = LeadConversionException::LEAD_ACCESS_DENIED;

	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;

	protected function describeViolation(FieldViolation $violation, string $language): string
	{
		if ($violation->message !== '')
		{
			return $violation->message;
		}

		return match ($violation->field)
		{
			'read' => $this->phrase('LEAD_READ_DENIED', $language),
			'update' => $this->phrase('LEAD_UPDATE_DENIED', $language),
			default => parent::describeViolation($violation, $language),
		};
	}
}
