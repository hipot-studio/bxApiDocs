<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto;

use Bitrix\AiAssistant\ScheduledTask\Model\ScheduledTaskTable;
use Bitrix\Rest\V3\Attribute\OrmEntity;
use Bitrix\Rest\V3\Dto\Dto;

#[OrmEntity(ScheduledTaskTable::class)]
final class ScheduledTaskOrmFilterDto extends Dto
{
	public ?int $id;
	public ?string $title;
	public ?string $status;
	public ?int $version;
	public ?string $deliveryMode;
	public ?string $nextExecAt;
	public ?string $createdAt;
	public ?string $updatedAt;
}
