<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Service\PublicKey;

enum CloudSharedKeyStatus
{
	case NOT_FETCHED;
	case DELIVERED;
	case FETCHED;
}
