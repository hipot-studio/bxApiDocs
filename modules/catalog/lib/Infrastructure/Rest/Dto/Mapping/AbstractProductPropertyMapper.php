<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;

/**
 * Shared row handling of the catalog.product.property.* mappers.
 *
 * Every resource of the family reads the same kind of source: an ORM entity object or an already
 * fetched array, mapped column by column and trimmed by the requested fields. A descendant keeps
 * only what actually differs: its column maps, its Dto and the mapping of a single row.
 */
abstract class AbstractProductPropertyMapper extends Mapper
{
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection($this->getDtoClass());
		$emptyFields = $fields === [];

		foreach ($items as $item)
		{
			$row = $this->toRow($item);
			if ($row === null)
			{
				continue;
			}

			$collection->add($this->mapItem($row, $fields, $emptyFields));
		}

		return $collection;
	}

	/**
	 * @return class-string<Dto>
	 */
	abstract protected function getDtoClass(): string;

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	abstract protected function mapItem(array $row, array $fields, bool $emptyFields): Dto;

	/**
	 * @return array<string, mixed>|null
	 */
	protected function toRow(mixed $item): ?array
	{
		if ($item instanceof EntityObject)
		{
			return $item->collectValues();
		}

		return is_array($item) ? $item : null;
	}

	/**
	 * The flags are BooleanField columns, so a value arrives already cast; the Y/N branch covers
	 * rows read outside the ORM object path.
	 */
	protected function toBool(mixed $value): ?bool
	{
		if ($value === null)
		{
			return null;
		}

		if (is_string($value))
		{
			return $value === 'Y';
		}

		return (bool)$value;
	}

	/**
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function shouldMap(string $fieldName, array $fields, bool $emptyFields): bool
	{
		if ($emptyFields)
		{
			return true;
		}

		return in_array($fieldName, $fields, true) || array_key_exists($fieldName, $fields);
	}
}
