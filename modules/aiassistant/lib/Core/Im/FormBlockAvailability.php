<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Core\Im;

use Bitrix\Im\V2\Application\Features;
use Bitrix\Main\Loader;

/**
 * Tells whether this portal shows the form block of a message. Like the file block, the block is
 * kept behind a portal option (`im.message_form_block_available`, `N` by default), so the presence
 * of the feature method alone answers nothing and its value is asked as well.
 *
 * An answer whose form block im refuses is published without the form, but the question would be
 * counted as delivered all the same: the right to ask is decided before the assembly, and this is
 * where a portal that cannot show the block says so.
 *
 * The answer is read once per request: an option flipped in the middle of one answer would leave
 * the record of a delivery nobody could see.
 */
final class FormBlockAvailability
{
	private const FORM_BLOCK_FEATURE_METHOD = 'isMessageFormBlockAvailable';

	private static ?bool $available = null;

	public static function isAvailable(): bool
	{
		return self::$available ??= Loader::includeModule('im')
			&& method_exists(Features::class, self::FORM_BLOCK_FEATURE_METHOD)
			&& Features::{self::FORM_BLOCK_FEATURE_METHOD}();
	}
}
