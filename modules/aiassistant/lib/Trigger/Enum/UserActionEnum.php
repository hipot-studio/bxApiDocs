<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum UserActionEnum: string
{
	case Click = 'click';
	case TimeEnd = 'time_end';
}
