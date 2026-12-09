<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Traits;

use Bitrix\Main\Type\DateTime;
use DateTimeInterface;

trait TimestampTrait
{
	protected function timestamp(mixed $value): int
	{
		return $this->timestampOrNull($value) ?? 0;
	}

	protected function timestampOrNull(mixed $value): ?int
	{
		if ($value instanceof DateTime || $value instanceof DateTimeInterface)
		{
			return $value->getTimestamp();
		}

		return $value === null ? null : (int)$value;
	}

	protected function minTimestamp(?int ...$values): ?int
	{
		$values = array_values(array_filter($values, static fn (?int $value): bool => $value !== null));

		return empty($values) ? null : min($values);
	}
}
