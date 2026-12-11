<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Entity\Marketing\Banner;

/**
 * How long a refusal of a banner holds: until the next day of the portal, or for good through the
 * common list of dismissed elements.
 */
enum BannerDismissMode: string
{
	case Day = 'day';
	case Forever = 'forever';
}
