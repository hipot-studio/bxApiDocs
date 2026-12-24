<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;

final class EmployeeLocationDto extends Dto
{
	public int $userId;
	public string $status;
	public ?array $office;
	public ?string $presence;
}
