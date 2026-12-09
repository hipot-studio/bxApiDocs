<?php

declare(strict_types=1);

namespace Bitrix\TasksMobile\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class TaskEmailFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
