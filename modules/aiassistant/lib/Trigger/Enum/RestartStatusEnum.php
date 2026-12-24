<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum RestartStatusEnum: int
{
	case InProgress = 2;
	case Rejected = 3;
}
