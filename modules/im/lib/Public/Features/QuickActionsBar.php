<?php

declare(strict_types=1);

namespace Bitrix\Im\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Opt-in for the quick actions bar above the message input. Default off, and subordinate to
 * QuickActions: the bar is shown only when both flags are on, while the other entry points of the
 * quick actions follow QuickActions alone. Ask it from the im module only: a flag class the kernel
 * cannot resolve counts as already rolled out and answers true.
 */
final class QuickActionsBar extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
