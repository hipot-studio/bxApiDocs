<?php

declare(strict_types=1);

namespace Bitrix\AI\Limiter\Enums;

enum SharedMonthlyPoolOutcome
{
	case Allowed;
	case Exhausted;
	case Unavailable;
}
