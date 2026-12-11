<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

final class FieldViolation
{
	/**
	 * @param int $entityTypeId the entity the field belongs to: the lead, a target, or 0 for a request parameter
	 */
	public function __construct(
		public readonly int $entityTypeId,
		public readonly string $field,
		public readonly string $title,
		public readonly string $message,
	)
	{
	}
}
