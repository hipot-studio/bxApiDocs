<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Gates the placement banner mechanism: manifests, selection, day state and the client slots.
 */
final class BannerSlotFeature extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
