<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Trait\EnumValuesTrait;

enum RecurrenceFrequency: string
{
	use EnumValuesTrait;

	case Daily = 'daily';
	case Weekly = 'weekly';
	case Monthly = 'monthly';

	public static function getDefault(): self
	{
		return self::Daily;
	}
}
