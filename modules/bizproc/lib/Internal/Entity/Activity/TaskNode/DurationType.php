<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * Time unit of a duration. Wire values repeat the legacy timeout units of bizproc activities
 * (TimeoutDurationType: s/m/h/d), so the node speaks the same language as the scheduler.
 */
enum DurationType: string
{
	case Second = 's';
	case Minute = 'm';
	case Hour = 'h';
	case Day = 'd';
}
