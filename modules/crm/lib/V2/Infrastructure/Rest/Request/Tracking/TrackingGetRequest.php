<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking;

use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * `crm.tracking.site.get`: the one point named as in {@see TrackingIdRequest} and the fields of it to answer.
 */
final class TrackingGetRequest extends TrackingIdRequest
{
	public ?SelectStructure $select = null;
}
