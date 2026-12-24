<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Enum;

enum RunStatus: string
{
	case Queued = 'queued';
	case Sending = 'sending';
	case WaitingCallback = 'waiting_callback';
	case Completing = 'completing';
	case Succeeded = 'succeeded';
	case RetryWait = 'retry_wait';
	case Failed = 'failed';
	case Skipped = 'skipped';
	case Unknown = 'unknown';
}
