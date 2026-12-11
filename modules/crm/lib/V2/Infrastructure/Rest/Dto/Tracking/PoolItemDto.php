<?php

declare(strict_types=1);

namespace Bitrix\Crm\V2\Infrastructure\Rest\Dto\Tracking;

use Bitrix\Main\Validation\Rule\InArray;
use Bitrix\Rest\V3\Attribute\Description;
use Bitrix\Rest\V3\Attribute\Editable;
use Bitrix\Rest\V3\Attribute\Filterable;
use Bitrix\Rest\V3\Attribute\Required;
use Bitrix\Rest\V3\Attribute\Title;
use Bitrix\Rest\V3\Dto\Dto;

/**
 * The external contract of a value of the pool of the end-to-end analytics: a phone number or an email the
 * distribution gives to the sources.
 *
 * An add takes the kind and the value; whether the number is a line and whether calls came to it are answered by a
 * read and never written. The kind and the value are editable by the action add: the schema of the tool of MCP and
 * the documentation take the editable fields of a method by the name of its action.
 */
#[Title('CRM tracking pool value')]
final class PoolItemDto extends Dto
{
	public const TYPES = ['phone', 'email'];

	#[Filterable]
	#[Editable(['add'])]
	#[Required(['add'])]
	#[InArray(self::TYPES, strict: true, showValues: true)]
	#[Description(
		'Kind of the value: phone - a phone number the calls come to, email - an email the mail comes to. The'
		. ' only field a list filters by, with the operator = alone.'
	)]
	public string $type;

	#[Editable(['add'])]
	#[Required(['add'])]
	#[Description(
		'Phone number or email. A write normalizes it as the screen of the pool does: a number is brought to E.164'
		. ' where it can be parsed, an email is trimmed and lowered; a wrong value is refused. On an add, the'
		. ' normalized value is at most 50 characters; a longer one is refused and nothing is written. A value'
		. ' already in the pool, a number of a line included, is answered without a write.'
	)]
	public string $value;

	#[Description(
		'Whether the number is one of an inbound line of the telephony: it is in the pool without being stored in'
		. ' it and cannot be removed. False for an email.'
	)]
	public bool $isLine;

	#[Description('Whether calls came to the number. Null for an email.')]
	public ?bool $isUsed;
}
