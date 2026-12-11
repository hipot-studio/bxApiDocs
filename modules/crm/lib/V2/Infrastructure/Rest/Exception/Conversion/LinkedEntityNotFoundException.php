<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Exception\Conversion;

use Bitrix\Crm\V2\Internal\Service\Conversion\Lead\LeadConversionException;

/**
 * The contact or the company to link does not exist or the user may not read it. The details list them
 * without a link: there is nothing the user may open.
 */
final class LinkedEntityNotFoundException extends ConversionException
{
	public const REASON = LeadConversionException::LINKED_ENTITY_NOT_FOUND;

	protected function buildDetails(string $language): array
	{
		$details = parent::buildDetails($language);
		foreach ($details['entities'] ?? [] as $index => $entity)
		{
			$details['entities'][$index]['url'] = null;
		}

		return $details;
	}
}
