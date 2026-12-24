<?php

declare(strict_types=1);

namespace Bitrix\Rest\Internal\Entity;

enum UsageDirection: string
{
	case Incoming = 'incoming';
	case Outgoing = 'outgoing';
}
