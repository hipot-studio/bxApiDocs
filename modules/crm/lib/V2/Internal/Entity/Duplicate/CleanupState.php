<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Entity\Duplicate;

enum CleanupState: string
{
	case None = 'none';
	case Keys = 'keys';
	case KeysDone = 'keys_done';
	case All = 'all';
}
