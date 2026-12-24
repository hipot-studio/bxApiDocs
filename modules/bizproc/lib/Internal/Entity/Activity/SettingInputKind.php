<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * How the value of a declaration input is normalized before comparison.
 */
enum SettingInputKind: string
{
	case Enum = 'enum';
	case Id = 'id';
	case String = 'string';
}
