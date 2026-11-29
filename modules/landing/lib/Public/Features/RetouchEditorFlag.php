<?php

declare(strict_types=1);

namespace Bitrix\Landing\Public\Features;

use Bitrix\Main\Config\Feature\AbstractFlag;

/**
 * Portal-wide switch of the retouch editor in the AI sites editor: enabled mounts the visualeditor
 * on a custom page, disabled keeps the frame of landing.customcode.
 *
 * The class name is the stored code of the flag, so the class must not be renamed or moved.
 */
final class RetouchEditorFlag extends AbstractFlag
{
	public function enabledByDefault(): bool
	{
		return false;
	}
}
