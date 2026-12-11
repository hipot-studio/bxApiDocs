<?php

namespace Bitrix\Rest\V3\Realisation\Dto;

use Bitrix\Main\Validation\Rule\PropertyValidationAttributeInterface;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Dto\Dto;

class DtoFieldDto extends Dto
{
	public string $name;
	public string $type;
	public ?string $title;
	public ?string $description;
	/** @var PropertyValidationAttributeInterface[] */
	#[ElementType('object')]
	public array $validationRules;
	/** @var string[]|null */
	#[ElementType('string')]
	public ?array $requiredGroups;
	public bool $filterable;
	public bool $sortable;
	public bool $editable;
	/** @var string[]|null */
	#[ElementType('string')]
	public ?array $editableGroups;
	public bool $multiple;
	public ?string $elementType;
}
