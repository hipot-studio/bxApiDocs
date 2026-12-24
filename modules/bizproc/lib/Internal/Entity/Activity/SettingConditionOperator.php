<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Entity\Activity;

/**
 * Operator of a declaration condition node: a group (all, any) or a leaf over one input.
 */
enum SettingConditionOperator: string
{
	case All = 'all';
	case Any = 'any';
	case Selected = 'selected';
	case Equals = 'eq';
	case In = 'in';
	case Contains = 'contains';
}
