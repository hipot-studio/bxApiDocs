<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Activity;

use Bitrix\Crm\V2\Infrastructure\Rest\Request\Structure\ActivityBindingParentStructure;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * `crm.activity.binding.bind` and `crm.activity.binding.unbind`: the activity and the one parent to bind it to or
 * to unbind it from.
 */
final class ActivityBindingRequest extends Request
{
	#[NotEmpty]
	#[PositiveNumber]
	public int $activityId;

	public ActivityBindingParentStructure $parent;
}
