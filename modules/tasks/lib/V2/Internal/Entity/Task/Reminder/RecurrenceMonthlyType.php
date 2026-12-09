<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Trait\EnumValuesTrait;

enum RecurrenceMonthlyType: int
{
	use EnumValuesTrait;

	case Absolute = 1;
	case Relative = 2;

	public static function getDefault(): self
	{
		return self::Absolute;
	}
}
