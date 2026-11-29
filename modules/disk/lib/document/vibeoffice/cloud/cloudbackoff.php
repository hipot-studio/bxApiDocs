<?php

declare(strict_types=1);

namespace Bitrix\Disk\Document\Vibeoffice\Cloud;

final class CloudBackoff
{
	public const MAX = 86400;

	public static function delay(int $attempts, \Closure $random): int
	{
		$base = $attempts >= 6 ? self::MAX : 3600 * 2 ** max(0, $attempts - 1);

		return $random(intdiv(4 * $base, 5), $base);
	}
}
