<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity\TaskNode;

/**
 * How the result of the task is decided when it has several executors (DTO-01).
 */
enum CompletionRule: string
{
	case Any = 'any';
	case All = 'all';
	case Vote = 'vote';
}
