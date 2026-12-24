<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto;

use Bitrix\AiAssistant\Infrastructure\Rest\V3\Dto\Mapping\ScheduledTaskMapper;
use Bitrix\Main\Validation\Rule\Length;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

#[MappedBy(ScheduledTaskMapper::class)]
final class ScheduledTaskItemDto extends Dto
{
	#[Filterable]
	#[Sortable]
	public ?int $id;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[NotEmpty]
	#[Length(max: 255)]
	#[Filterable]
	#[Sortable]
	public ?string $title;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[NotEmpty]
	public ?string $prompt;

	#[Required(['add'])]
	#[Editable(['add', 'update'])]
	#[NotEmpty]
	public ?array $schedule;

	#[Editable(['add', 'update'])]
	#[Filterable]
	public ?string $deliveryMode;

	#[Editable(['add', 'update'])]
	public ?int $deliveryChatId;

	#[Filterable]
	#[Sortable]
	public ?string $status;

	#[Filterable]
	#[Sortable]
	public ?int $version;

	#[Filterable]
	#[Sortable]
	public ?string $nextExecAt;

	#[Filterable]
	#[Sortable]
	public ?string $createdAt;

	#[Filterable]
	#[Sortable]
	public ?string $updatedAt;

	public ?array $lastRun;

	// stdClass rather than array: a stored empty object must stay {} in the response, not []
	public ?\stdClass $state;

	public ?string $lastSuccessAt;
}
