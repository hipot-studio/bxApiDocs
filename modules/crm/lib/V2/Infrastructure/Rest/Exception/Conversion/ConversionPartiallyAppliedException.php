<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The conversion failed after the first write; nothing is removed. The details list what was created and linked,
 * the step that failed and whether the lead is converted, so a retry can link what exists instead of creating it.
 */
final class ConversionPartiallyAppliedException extends ConversionException
{
	public const REASON = LeadConversionException::CONVERSION_PARTIALLY_APPLIED;

	protected function buildDetails(string $language): array
	{
		$details = parent::buildDetails($language);
		$details['leadConverted'] = $this->refusal->isLeadConverted();

		return $details;
	}
}
