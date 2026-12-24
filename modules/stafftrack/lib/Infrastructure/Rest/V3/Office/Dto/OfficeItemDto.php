<?php

declare(strict_types=1);

namespace Bitrix\StaffTrack\Infrastructure\Rest\V3\Office\Dto;

use Bitrix\Rest\V3\Dto\Dto;

final class OfficeItemDto extends Dto
{
	public int $id;
	public string $title;
	public ?string $description;
	public array $address;
	public int $geoRadius;
	public ?array $workingHours;
	public array $workingDays;
	public ?array $officeManager;
	public string $staffVisibility;
	public array $photos;
	public int $assignedCount;
}
