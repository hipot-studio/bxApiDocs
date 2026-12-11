<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The user may not move the lead to the converted status.
 */
final class LeadStatusAccessDeniedException extends ConversionException
{
	public const REASON = LeadConversionException::LEAD_STATUS_ACCESS_DENIED;

	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;
}
