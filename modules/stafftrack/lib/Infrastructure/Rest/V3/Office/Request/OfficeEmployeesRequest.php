<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;
use Bitrix\Rest\V3\Structure\PaginationStructure;

final class OfficeEmployeesRequest extends Request
{
	public int $officeId;
	public array $departmentIds = [];
	public bool $withSubdepartments = false;
	public array $userIds = [];
	public ?PaginationStructure $pagination = null;
}
