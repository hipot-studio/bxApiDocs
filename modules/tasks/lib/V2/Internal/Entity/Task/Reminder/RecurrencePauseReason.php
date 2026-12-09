<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;

use Bitrix\Tasks\V2\Internal\Entity\Trait\EnumValuesTrait;

enum RecurrencePauseReason: string
{
	use EnumValuesTrait;

	case Completed = 'completed';
	case NoDeadline = 'noDeadline';
	case DeadlineBoundary = 'deadlineBoundary';
}
