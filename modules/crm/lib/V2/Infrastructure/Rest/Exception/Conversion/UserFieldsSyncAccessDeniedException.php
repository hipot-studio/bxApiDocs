<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * Only an administrator of the CRM may create the missing user fields.
 */
final class UserFieldsSyncAccessDeniedException extends ConversionException
{
	public const REASON = LeadConversionException::USER_FIELDS_SYNC_ACCESS_DENIED;

	protected const STATUS = \CRestServer::STATUS_FORBIDDEN;
}
