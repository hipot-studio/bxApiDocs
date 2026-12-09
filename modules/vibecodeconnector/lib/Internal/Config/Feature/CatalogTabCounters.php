<?php

declare(strict_types=1);

namespace Bitrix\Vibecodeconnector\Internal\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Counters on the tabs of the app catalog, web and mobile; hidden while the flag is off.
 */
final class CatalogTabCounters extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
