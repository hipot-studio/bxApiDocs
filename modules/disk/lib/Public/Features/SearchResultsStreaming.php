<?php

declare(strict_types=1);

namespace Bitrix\Disk\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Search results of a folder list available while its connected folders are still being searched.
 */
final class SearchResultsStreaming extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
