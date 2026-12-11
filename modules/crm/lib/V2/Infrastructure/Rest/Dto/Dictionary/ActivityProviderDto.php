<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Dictionary;

use Bitrix\Crm\V2\Infrastructure\Rest\Dto\Mapping\Dictionary\ActivityProviderDtoMapper;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;

/**
 * The types are a collection rather than an array: only a collection with its element type is described
 * by the published schema of the API down to the fields of an element.
 */
#[Title('activity provider')]
#[MappedBy(ActivityProviderDtoMapper::class)]
final class ActivityProviderDto extends Dto
{
	#[Filterable]
	#[Sortable]
	public string $id;

	public string $name;

	#[Filterable]
	public bool $isAvailable;

	#[Filterable]
	public bool $isActive;

	#[ElementType(ActivityProviderTypeDto::class)]
	public DtoCollection $types;

	public ?string $defaultTypeId;

	/** @var list<string> */
	public array $capabilities;
}
