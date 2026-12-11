<?php

namespace Bitrix\Rest\V3\Realisation\Dto\Field;

use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\MappedBy;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Realisation\Dto\Mapping\CustomMapper;

#[MappedBy(CustomMapper::class)]
class CustomDto extends Dto
{
	#[Filterable]
	#[Sortable]
	public int $id;

	#[Required]
	#[Filterable]
	public string $entityId;

	#[Filterable]
	#[Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	public string $name;

	#[Filterable]
	#[Sortable]
	#[Required(['add'])]
	#[Editable(['add'])]
	public string $userTypeId;

	#[Filterable]
	#[Sortable]
	#[Editable]
	public ?string $xmlId;

	#[Filterable]
	#[Sortable]
	#[Editable]
	public int $sort;

	#[Filterable]
	#[Editable(['add'])]
	public bool $isMultiple;

	#[Filterable]
	#[Editable]
	public bool $isMandatory;

	#[Filterable]
	#[InArray(
		validValues: ['N', 'I', 'E', 'S'],
		strict: false,
		showValues: true
	)]
	#[Editable]
	public string $showFilter;

	#[Filterable]
	#[Editable]
	public bool $showInList;

	#[Filterable]
	#[Editable]
	public bool $editInList;

	#[Filterable]
	#[Editable]
	public bool $isSearchable;

	#[Editable]
	public array $settings;

	#[Editable]
	public null|array|string $editFormLabel;

	#[Editable]
	public null|array|string $listColumnLabel;

	#[Editable]
	public null|array|string $listFilterLabel;

	#[Editable]
	public null|array|string $errorMessage;

	#[Editable]
	public null|array|string $helpMessage;
}