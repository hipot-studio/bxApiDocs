<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\PaginationStructure;

final class DepartmentLocationsRequest extends Request
{
	public int $departmentId;
	public ?PaginationStructure $pagination = null;
}
