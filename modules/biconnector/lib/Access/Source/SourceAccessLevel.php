<?php

declare(strict_types=1);

namespace Bitrix\BIConnector\Access\Source;

/**
 * Level of access to an external source. The values are the ones stored in the S<id> cells.
 */
enum SourceAccessLevel: int
{
	case None = 0;
	case Use = 1;
	case Manage = 2;

	public static function fromStoredValue(mixed $value): self
	{
		return self::tryFrom((int)$value) ?? self::None;
	}

	public function isAtLeast(self $level): bool
	{
		return $this->value >= $level->value;
	}
}
