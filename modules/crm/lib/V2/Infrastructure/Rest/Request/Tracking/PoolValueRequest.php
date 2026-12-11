<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking\PoolItemDto;
use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Rest\V3\Interaction\Request\Request;

/**
 * `crm.tracking.pool.remove`: the value of the pool to remove, named by its kind and the value itself - a number of
 * a line of the telephony has no row of the pool, so there is no identifier to name a value by.
 *
 * A kind out of {@see PoolItemDto::TYPES} is refused when the request is built, before the action asks the rights.
 */
final class PoolValueRequest extends Request
{
	#[InArray(PoolItemDto::TYPES, strict: true, showValues: true)]
	public string $type;

	public string $value;
}
