<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum ProgressStatusEnum: int
{
	case Empty = 0;
	case Started = 1;
	case InProgress = 2;
	case Completed = 3;
	case Click = 4;
	case Cancelled = 5;
	case Rejected = 6;
	case Reopened = 7;
}
