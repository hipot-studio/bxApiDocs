<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Public\Feature\AiAgent;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Option;

/** Portal-only flag; per-user rules are unsupported. */
final class BiDashboardAgentFlag extends AbstractFlag
{
	public static function isEnabledForPortal(): bool
	{
		return Feature::isEnabled(static::class, new Feature\Context());
	}

	public function enabledByDefault(): bool
	{
		return Option::get('bizproc', 'bitrix_ai_bi_dashboard_available', 'N') === 'Y';
	}
}
