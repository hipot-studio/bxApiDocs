<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\Analytics;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * The product analytics events of bizproc. On by default: the flag is the way to stop the markup on a portal
 * without a release, should it cost the start of a process too much or flood the analytics.
 */
final class AnalyticsMarkupFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
