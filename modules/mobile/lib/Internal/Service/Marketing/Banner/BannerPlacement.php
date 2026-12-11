<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Service\Marketing\Banner;

final class BannerPlacement
{
	/** @param string[] $placements */
	public static function matches(array $placements, string $placement): bool
	{
		return in_array($placement, $placements, true)
			|| (
				in_array('crm.list', $placements, true)
				&& preg_match('/^crm\.[a-z][a-zA-Z0-9]*\.list$/D', $placement) === 1
			)
		;
	}
}
