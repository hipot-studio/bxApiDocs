<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\ScheduledTask\Enum;

enum ScheduleType: string
{
	case Once = 'once';
	case Daily = 'daily';
	case Weekly = 'weekly';
	case Monthly = 'monthly';
}
