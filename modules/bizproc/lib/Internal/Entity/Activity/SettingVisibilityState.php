<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * State of a setting computed from its visibility or depends declaration.
 */
enum SettingVisibilityState: string
{
	case Visible = 'visible';
	case Hidden = 'hidden';
	case Unknown = 'unknown';
}
