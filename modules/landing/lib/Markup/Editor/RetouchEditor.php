<?php

declare(strict_types=1);

namespace Bitrix\Landing\Markup\Editor;

use Bitrix\Landing\Public\Features\RetouchEditorFlag;
use Bitrix\Main\Config\Feature;
use Bitrix\Main\Config\Feature\Context;
use Bitrix\Main\Loader;

/**
 * The single decision whether the retouch editor mode is available on the portal: the visualeditor
 * module is connected and the portal flag is enabled. The rights of the user and the kind of the page
 * are checked by the callers.
 */
final class RetouchEditor
{
	/**
	 * The flag is read without a user, so user rules do not split the portal. The value is not cached
	 * here: every new request sees the current state.
	 */
	public static function isAvailable(): bool
	{
		return Feature::isEnabled(RetouchEditorFlag::class, new Context())
			&& Loader::includeModule('visualeditor')
		;
	}
}
