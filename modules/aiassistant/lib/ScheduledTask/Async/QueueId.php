<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Async;

enum QueueId: string
{
	case Execute = 'aiassistant_scheduled_task_execute';
}
