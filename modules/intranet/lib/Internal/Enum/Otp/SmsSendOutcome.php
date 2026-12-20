<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Internal\Enum\Otp;

enum SmsSendOutcome: string
{
	case Sent = 'sent';
	case Failed = 'failed';
}
