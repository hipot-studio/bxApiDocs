<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Internal\Service\Conversion\Lead;

enum UserFieldsSyncMode: string
{
	case Create = 'create';
	case Skip = 'skip';
}
