<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

final class ConvertedEntity
{
	public function __construct(
		public readonly int $entityTypeId,
		public readonly int $id,
		public readonly ConversionAction $action,
	)
	{
	}
}
