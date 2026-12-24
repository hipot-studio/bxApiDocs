<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Request;

use Bitrix\Rest\V3\Interaction\Request\Request;

final class AddOfficeEmployeesRequest extends Request
{
	public int $officeId;
	public array $departmentIds = [];
	public bool $withSubdepartments = false;
	public array $userIds = [];
	public ?string $movesFingerprint = null;
}
