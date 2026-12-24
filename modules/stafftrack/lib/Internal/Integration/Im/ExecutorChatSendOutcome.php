<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Internal\Integration\Im;

enum ExecutorChatSendOutcome
{
	case Sent;
	case Skipped;
	case LeaseLost;
}
