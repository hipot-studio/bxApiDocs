<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * What the save does with the value of a setting its `Visibility` hides: clears it or keeps it as it came.
 */
enum SettingHiddenValuePolicy: string
{
	case Clear = 'clear';
	case Preserve = 'preserve';
}
