<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Audit;

use InvalidArgumentException;

final class AuditBulkDetails
{
	public static function isBulkEvent(string $eventCode): bool
	{
		return AuditEventCodeRegistry::has($eventCode)
			&& AuditEventCodeRegistry::get($eventCode)['requiredDetailKeys'] === ['objectCount'];
	}

	public static function validate(array $details): void
	{
		if (array_keys($details) !== ['objectCount'] || !is_int($details['objectCount']) || $details['objectCount'] <= 0)
		{
			throw new InvalidArgumentException('Bulk audit details must contain a positive objectCount.');
		}
	}
}
