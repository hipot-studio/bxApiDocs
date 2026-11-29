<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Request\B2e;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Sign\Rest\V3\Attribute\FreeMap;
use Bitrix\Sign\Rest\V3\Request\SignRestRequest;

/**
 * The keys of the fields are checked by the action, their values by the format of each field.
 */
class UpdateLegalProfileRequest extends SignRestRequest
{
	#[PositiveNumber]
	public int $userId;

	#[NotEmpty]
	#[FreeMap]
	public array $fields;
}
