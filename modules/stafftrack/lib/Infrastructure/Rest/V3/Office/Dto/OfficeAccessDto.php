<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;

final class OfficeAccessDto extends Dto
{
	public bool $create;
	public bool $update;
	public bool $delete;
	public bool $manageAccess;
	public bool $viewEmployees;
}
