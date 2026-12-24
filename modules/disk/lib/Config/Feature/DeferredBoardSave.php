<?php

declare(strict_types=1);

namespace Bitrix\Disk\Config\Feature;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Kill switch of the deferred save of boards: while it is off, a board the Flip backend is still preparing
 * is not queued for a later save, and messages already queued are acknowledged without saving.
 */
final class DeferredBoardSave extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return true;
	}
}
