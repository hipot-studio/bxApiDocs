<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

final class LeadConversionResult
{
	/**
	 * @param ConvertedEntity[] $entities
	 */
	public function __construct(
		public readonly int $leadId,
		public readonly array $entities,
	)
	{
	}
}
