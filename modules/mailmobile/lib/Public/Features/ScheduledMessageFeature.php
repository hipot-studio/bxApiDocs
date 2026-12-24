<?php

declare(strict_types=1);

namespace Bitrix\MailMobile\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

final class ScheduledMessageFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
