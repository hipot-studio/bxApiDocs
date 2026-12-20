<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class VacationAutoReplyFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
