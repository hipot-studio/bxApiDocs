<?php declare(strict_types=1);

namespace Bitrix\AiAssistant\Trigger\Enum;

enum RestartRuleEnum: string
{
	case SecondsCount = 'seconds_count';
	case NextDay = 'next_day';
	case NextWeek = 'next_week';
	case NextYear = 'next_year';
}
