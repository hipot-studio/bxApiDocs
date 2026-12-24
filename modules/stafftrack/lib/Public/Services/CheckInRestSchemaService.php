<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Public\Services;

use Bitrix\StaffTrack\Internal\Integration\Rest\RestSchemaCache;

final class CheckInRestSchemaService
{
	public function refresh(): void
	{
		RestSchemaCache::clean();
	}
}
