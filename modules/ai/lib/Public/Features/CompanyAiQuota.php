<?php

declare(strict_types=1);

namespace Bitrix\AI\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class CompanyAiQuota extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
