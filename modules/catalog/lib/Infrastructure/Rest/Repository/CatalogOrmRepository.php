<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Repository;

use Bitrix\Main\ORM\Objectify\Collection;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\ORM\Query\Query;
use Bitrix\Rest\V3\Data\OrmRepository;
use Bitrix\Rest\V3\Dto\Dto;
use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\DtoField;
use Bitrix\Rest\V3\Dto\TypeHelper;
use Bitrix\Rest\V3\Structure\Filtering\FilterStructure;
use Bitrix\Rest\V3\Structure\Ordering\OrderStructure;
use Bitrix\Rest\V3\Structure\PaginationStructure;
use Bitrix\Rest\V3\Structure\SelectStructure;

/**
 * OrmRepository with support for AND-composed extra array filters (ACL / DOC_TYPE).
 *
 * Two read paths share one query: objects (Field::cast turns NULL of a non-nullable
 * field into 0 / '' / 0.0) and array rows, which keep stored values and are mapped
 * by the declared DTO property type.
 */
final class CatalogOrmRepository extends OrmRepository
{
	/**
	 * @param list<array|null> $extraArrayFilters classic ORM filter arrays ANDed into the query
	 */
	public function getCollectionWithExtraFilters(
		?SelectStructure $select = null,
		?FilterStructure $filter = null,
		?OrderStructure $order = null,
		?PaginationStructure $page = null,
		array $extraArrayFilters = [],
	): Collection {
		$query = $this->getQuery($select, $filter, $order, $page);
		$this->applyExtraArrayFilters($query, $extraArrayFilters);

		return $query->fetchCollection();
	}

	public function getEntityById(int $id, ?SelectStructure $select = null): ?EntityObject
	{
		$filter = (new FilterStructure())->where('id', $id);

		$query = $this->getQuery($select, $filter, null, PaginationStructure::create(['limit' => 1]));
		foreach ($query->fetchCollection() as $object)
		{
			return $object;
		}

		return null;
	}

	/**
	 * Same query as {@see getCollectionWithExtraFilters()}, fetched as arrays: no Field::cast,
	 * so NULL stays NULL and boolean fields keep the stored Y/N. The primary key is always in the row,
	 * as on the object path.
	 *
	 * @param list<array|null> $extraArrayFilters classic ORM filter arrays ANDed into the query
	 * @return list<array<string, mixed>> rows keyed by ORM field names
	 */
	public function getRowsWithExtraFilters(
		?SelectStructure $select = null,
		?FilterStructure $filter = null,
		?OrderStructure $order = null,
		?PaginationStructure $page = null,
		array $extraArrayFilters = [],
	): array {
		$query = $this->getQuery($select, $filter, $order, $page);
		$this->ensurePrimarySelected($query);
		$this->applyExtraArrayFilters($query, $extraArrayFilters);

		return $query->exec()->fetchAll();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function getRowById(int $id, ?SelectStructure $select = null): ?array
	{
		$filter = (new FilterStructure())->where('id', $id);

		$rows = $this->getRowsWithExtraFilters($select, $filter, null, PaginationStructure::create(['limit' => 1]));

		return $rows[0] ?? null;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public function mapRow(array $row): Dto
	{
		/** @var Dto $dto */
		$dto = $this->dtoClass::create();
		$dtoFields = $dto->getFields();

		foreach ($row as $key => $value)
		{
			$key = (string)$key;
			if (str_starts_with($key, 'UF_'))
			{
				$dto->{$key} = $value;

				continue;
			}

			$dtoProperty = self::mapOrmFieldToDtoProperty($key);
			$field = $dtoFields[$dtoProperty];
			if ($field === null)
			{
				continue;
			}

			if ($field->getType() !== DtoField::DTO_FIELD_TYPE_PROPERTY)
			{
				// dynamic field: no declared type to cast to, stored as the object path does
				$dto->{$dtoProperty} = $value;

				continue;
			}

			if ($value === null && !$field->isNullable())
			{
				$value = self::getTypeDefaultValue($field->getPropertyType());
				if ($value === null)
				{
					continue;
				}
			}

			$dto->{$dtoProperty} = $value === null ? null : self::castRowValue($field, $value);
		}

		return $dto;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	public function mapRows(array $rows): DtoCollection
	{
		$dtoCollection = new DtoCollection($this->dtoClass);

		foreach ($rows as $row)
		{
			$dtoCollection->add($this->mapRow($row));
		}

		return $dtoCollection;
	}

	public function mapCollection(Collection $collection): DtoCollection
	{
		return $this->mapCollectionToDto($collection);
	}

	public function mapEntity(EntityObject $object): Dto
	{
		return $this->mapObjectToDto($object, $this->dtoClass);
	}

	/**
	 * Value the object path produced for NULL in a non-nullable field; null when the type has none.
	 */
	private static function getTypeDefaultValue(string $propertyType): int|float|string|bool|null
	{
		return match ($propertyType)
		{
			'int' => 0,
			'float' => 0.0,
			'string' => '',
			'bool' => false,
			default => null,
		};
	}

	private static function castRowValue(DtoField $field, mixed $value): mixed
	{
		$propertyType = $field->getPropertyType();

		return match (true)
		{
			$propertyType === 'int' && is_scalar($value) => (int)$value,
			$propertyType === 'float' && is_scalar($value) => (float)$value,
			$propertyType === 'string' && is_scalar($value) => (string)$value,
			$propertyType === 'bool' => self::castRowBool($value, $field->getPropertyName()),
			TypeHelper::isBackedEnum($propertyType) => self::castRowEnum($propertyType, $value, $field->getPropertyName()),
			default => $value,
		};
	}

	private static function castRowBool(mixed $value, string $dtoProperty): bool
	{
		return match ($value)
		{
			true, 'Y', '1', 1 => true,
			false, 'N', '0', 0, '' => false,
			default => throw new \UnexpectedValueException(sprintf(
				'ORM value %s for DTO property "%s" cannot be mapped to bool.',
				var_export($value, true),
				$dtoProperty,
			)),
		};
	}

	/**
	 * Same contract as the object path: a stored value outside the enum is corrupt data, not null.
	 *
	 * @param class-string<\BackedEnum> $enumClass
	 */
	private static function castRowEnum(string $enumClass, mixed $value, string $dtoProperty): \BackedEnum
	{
		if ($value instanceof $enumClass)
		{
			return $value;
		}

		$enumValue = null;
		$backingType = (new \ReflectionEnum($enumClass))->getBackingType()?->getName();
		if (
			($backingType === 'int' && (is_int($value) || (is_string($value) && is_numeric($value))))
			|| ($backingType === 'string' && (is_string($value) || is_int($value)))
		)
		{
			$enumValue = $enumClass::tryFrom($backingType === 'int' ? (int)$value : (string)$value);
		}

		return $enumValue ?? throw new \UnexpectedValueException(sprintf(
			'ORM value %s for DTO property "%s" cannot be mapped to enum %s (backing type: %s).',
			var_export($value, true),
			$dtoProperty,
			$enumClass,
			$backingType ?? 'unknown',
		));
	}

	/**
	 * Query::buildQuery adds a missing primary key as a hidden object field, and fetch() drops it,
	 * so a row read needs the key in the explicit select.
	 */
	private function ensurePrimarySelected(Query $query): void
	{
		$select = $query->getSelect();
		$selectedFields = array_filter($select, 'is_int', ARRAY_FILTER_USE_KEY);

		$missingPrimary = [];
		foreach ($query->getEntity()->getPrimaryArray() as $primaryField)
		{
			if (!in_array($primaryField, $selectedFields, true))
			{
				$missingPrimary[] = $primaryField;
			}
		}

		if ($missingPrimary !== [])
		{
			$query->setSelect(array_merge($missingPrimary, $select));
		}
	}

	/**
	 * @param list<array|null> $extraArrayFilters
	 */
	private function applyExtraArrayFilters(Query $query, array $extraArrayFilters): void
	{
		foreach ($extraArrayFilters as $arrayFilter)
		{
			if (!is_array($arrayFilter) || $arrayFilter === [])
			{
				continue;
			}

			// Nested group keeps client OR from bypassing ACL (Engine modifyListActionParameters).
			$query->addFilter(null, $arrayFilter);
		}
	}
}
