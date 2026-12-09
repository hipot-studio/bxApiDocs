<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Trait\EnumValuesTrait;

enum RecurrenceEndType: string
{
	use EnumValuesTrait;

	case TaskDeadline = 'taskDeadline';
	case Date = 'date';
	case Count = 'count';
}
