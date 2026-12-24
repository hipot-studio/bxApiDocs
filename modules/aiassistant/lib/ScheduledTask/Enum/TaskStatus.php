<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Enum;

enum TaskStatus: string
{
	case Active = 'active';
	case Running = 'running';
	case Paused = 'paused';
	case Completed = 'completed';
	case Failed = 'failed';
	case Cancelled = 'cancelled';
}
