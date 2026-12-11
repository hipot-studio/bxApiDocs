<?php

declare(strict_types=1);

namespace Bitrix\Booking\Internals\Integration\Voximplant;

/**
 * Local copy of the call completion codes recognized by voximplant.
 * Source: CVoxImplantHistory::getStatusText() (voximplant/classes/general/vi_history.php),
 * which exposes only the text lookup, so the set has to be mirrored here.
 */
final class CallResultCode
{
	private const KNOWN = [
		'200',
		'304',
		'603',
		'603-S',
		'403',
		'404',
		'486',
		'484',
		'500',
		'503',
		'480',
		'402',
		'402-B24',
		'423',
	];

	public static function isKnown(string|null $code): bool
	{
		return in_array($code, self::KNOWN, true);
	}
}
