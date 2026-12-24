<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Enum;

enum ScenarioCompletedStatus: string
{
	case Success = 'success';
	case Failed = 'failed';
	case Cancelled = 'cancelled';
	case Timeout = 'timeout';
	case Error = 'error';
}
