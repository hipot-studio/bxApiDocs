<?php

namespace Bitrix\CatalogMobile\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;

/**
 * Base of the mappers that build a Dto by hand out of a row of a query.
 *
 * Every level filters by its own list of requested fields exactly once: a plain field is named by value,
 * a field asked for a level deeper is named by key, and the sub-list under such a key belongs to the
 * nested object. An empty list means "every field of this level".
 */
abstract class AbstractSelectiveMapper extends Mapper
{
	/**
	 * A field left out of the request stays uninitialized and never reaches the answer, so its value is
	 * not built either.
	 */
	protected function assign(Dto $dto, string $propertyName, array $fields, callable $value): void
	{
		if ($this->isRequested($propertyName, $fields))
		{
			$dto->{$propertyName} = $value();
		}
	}

	protected function isRequested(string $propertyName, array $fields): bool
	{
		return $fields === []
			|| in_array($propertyName, $fields, true)
			|| array_key_exists($propertyName, $fields)
		;
	}

	protected function nestedFields(string $propertyName, array $fields): array
	{
		$nested = $fields[$propertyName] ?? null;

		return is_array($nested) ? $nested : [];
	}

	/**
	 * A date arrives from the query as an object of the ORM; anything else is no date at all.
	 */
	protected static function toDateTime(mixed $value): ?DateTime
	{
		if ($value instanceof DateTime)
		{
			return $value;
		}

		return $value instanceof Date ? DateTime::createFromTimestamp($value->getTimestamp()) : null;
	}

	protected static function toNullableInt(mixed $value): ?int
	{
		return $value === null || $value === '' ? null : (int)$value;
	}

	protected static function toNullableString(mixed $value): ?string
	{
		return $value === null ? null : (string)$value;
	}
}
