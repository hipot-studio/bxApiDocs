<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Mail\Internal\Service\NewMail\NewMailSwitch;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;

final class MigrationAnnouncementFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn(Context $context): bool => (new NewMailSwitch())->isShown(),
		];
	}
}
