<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Request\Tracking;

use Bitrix\Rest\V3\Structure\FieldsStructure;

/**
 * `crm.tracking.site.update`, `crm.tracking.b24site.update`: the values to write into the one point of tracking
 * named as in {@see TrackingIdRequest}.
 */
final class TrackingUpdateRequest extends TrackingIdRequest
{
	public FieldsStructure $fields;
}
