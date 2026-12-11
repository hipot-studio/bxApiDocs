<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Dictionary;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The directions are an object keyed by `incoming`, `outgoing` and `undefined`, never a list: a kind without
 * a direction answers `{}`. An empty PHP array would reach the client as `[]`, so the value is an object.
 */
#[Title('activity provider type')]
final class ActivityProviderTypeDto extends Dto
{
	public string $providerTypeId;

	public string $name;

	public object $directions;
}
