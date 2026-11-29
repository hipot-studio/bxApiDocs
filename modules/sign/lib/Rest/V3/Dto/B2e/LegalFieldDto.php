<?php

declare(strict_types=1);

namespace Bitrix\Sign\Rest\V3\Dto\B2e;

use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Sign\Item\B2e\LegalInfo\LegalFieldDescriptor;

class LegalFieldDto extends Dto
{
	#[Title('Code of the legal field, for example UF_LEGAL_SNILS')]
	public string $code;

	#[Title(
		'Format of the value: string, snils, inn, date, address, url, enumeration or fullname; '
		. 'treat any other type as not writable'
	)]
	public string $type;

	#[Title('Caption of the field in the language of the portal')]
	public string $caption;

	#[Title('Whether a value of the field can be written by sign.b2e.legal.profile.update')]
	public bool $writable;

	#[Title(
		'Placeholder of the field for the employee in a docx template, '
		. 'null when the field is not offered in templates'
	)]
	public ?string $signerPlaceholder;

	#[Title(
		'Placeholder of the field for the company representative in a docx template, '
		. 'null when the field is not offered in templates'
	)]
	public ?string $assigneePlaceholder;

	#[Title('Options of an enumeration field as a list of {id, value}; null for other formats')]
	public ?array $options;

	public static function fromDescriptor(LegalFieldDescriptor $descriptor): self
	{
		$dto = static::create();
		$dto->code = $descriptor->code;
		$dto->type = $descriptor->format?->value ?? $descriptor->rawType;
		$dto->caption = $descriptor->caption;
		$dto->writable = $descriptor->writable;
		$dto->signerPlaceholder = $descriptor->signerPlaceholder;
		$dto->assigneePlaceholder = $descriptor->assigneePlaceholder;
		$dto->options = $descriptor->options;

		return $dto;
	}
}
