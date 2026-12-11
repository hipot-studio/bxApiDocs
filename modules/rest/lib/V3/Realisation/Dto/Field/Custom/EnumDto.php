<?php

namespace Bitrix\Rest\V3\Realisation\Dto\Field\Custom;

use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Sortable;
use Bitrix\Rest\V3\Dto\Dto;

class EnumDto extends Dto
{
	#[Filterable, Sortable]
	public int $id;

	#[Filterable]
	#[Required()]
	public string $entityId;

	#[Filterable]
	#[Required(['add'])]
	#[Editable(['add'])]
	public int $fieldId;

	#[Sortable]
	#[Required(['add'])]
	#[Editable]
	#[NotEmpty(allowZero: true, allowSpaces: true)]
	public string $value;

	#[Editable]
	public bool $isDefault;

	#[Sortable]
	#[Editable]
	public int $sort;

	#[Sortable]
	#[Editable]
	public string $xmlId;
}