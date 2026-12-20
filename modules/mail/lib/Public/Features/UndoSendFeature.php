<?php

declare(strict_types=1);

namespace Bitrix\Mail\Public\Features;

use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\AbstractFlag;
use Bitrix\Main\Config\Feature\Context;

final class UndoSendFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}

	public function getRequirements(): array
	{
		return [
			static fn(Context $context): bool => Feature::isEnabled(ScheduledMessageFeature::class, $context),
		];
	}
}
