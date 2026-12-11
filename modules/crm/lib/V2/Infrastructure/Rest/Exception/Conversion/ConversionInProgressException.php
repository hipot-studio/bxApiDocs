<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * Another call is converting the same lead.
 */
final class ConversionInProgressException extends ConversionException
{
	public const REASON = LeadConversionException::CONVERSION_IN_PROGRESS;

	protected const STATUS = \CRestServer::STATUS_CONFLICT;
}
