<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking;

use Bitrix\Crm\V2\Infrastructure\Rest\Validation\Rule\ElementsType;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\ElementType;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of the distribution of the pool over an active source of the end-to-end analytics: the
 * phone numbers and the emails of the pool the source holds.
 *
 * Every field is only read: a write takes the kind and the values of the sources outside the fields of a DTO.
 */
#[Title('CRM tracking distribution of a source')]
final class DistributionDto extends Dto
{
	#[Description('Identifier of the active source.')]
	public int $sourceId;

	#[ElementType('string')]
	#[ElementsType(Type::String)]
	#[Description(
		'Phone numbers of the pool the source holds: the call tracker shows them on the sites to the visitors of'
		. ' the source, and the calls to them are counted to it.'
	)]
	public array $phones;

	#[ElementType('string')]
	#[ElementsType(Type::String)]
	#[Description(
		'Emails of the pool the source holds: the call tracker shows them on the sites to the visitors of the'
		. ' source, and the mail to them is counted to it.'
	)]
	public array $emails;
}
