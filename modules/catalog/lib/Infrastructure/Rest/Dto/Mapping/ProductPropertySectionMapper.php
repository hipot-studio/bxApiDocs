<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertySectionDto;

/**
 * Maps SectionPropertyTable rows (entity objects or fetched arrays) to ProductPropertySectionDto.
 *
 * Rows are read by their ORM column names only: a column the service did not select leaves the
 * property uninitialized instead of reporting a fabricated null. The same mapper serves `get`,
 * `list` and `set`, so all three actions answer with the same set of keys.
 */
final class ProductPropertySectionMapper extends AbstractProductPropertyMapper
{
	/** DTO property => ORM column. */
	private const INT_COLUMNS = [
		'propertyId' => 'PROPERTY_ID',
		'sectionId' => 'SECTION_ID',
		'iblockId' => 'IBLOCK_ID',
	];

	private const STRING_COLUMNS = [
		'displayType' => 'DISPLAY_TYPE',
		'filterHint' => 'FILTER_HINT',
	];

	private const BOOL_COLUMNS = [
		'smartFilter' => 'SMART_FILTER',
		'displayExpanded' => 'DISPLAY_EXPANDED',
	];

	protected function getDtoClass(): string
	{
		return ProductPropertySectionDto::class;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function mapItem(array $row, array $fields, bool $emptyFields): ProductPropertySectionDto
	{
		$dto = new ProductPropertySectionDto();

		foreach (self::INT_COLUMNS as $property => $column)
		{
			if ($this->shouldMap($property, $fields, $emptyFields) && array_key_exists($column, $row))
			{
				$value = $row[$column];
				$dto->{$property} = $value === null ? null : (int)$value;
			}
		}

		foreach (self::STRING_COLUMNS as $property => $column)
		{
			if ($this->shouldMap($property, $fields, $emptyFields) && array_key_exists($column, $row))
			{
				$value = $row[$column];
				$dto->{$property} = $value === null ? null : (string)$value;
			}
		}

		foreach (self::BOOL_COLUMNS as $property => $column)
		{
			if ($this->shouldMap($property, $fields, $emptyFields) && array_key_exists($column, $row))
			{
				$dto->{$property} = $this->toBool($row[$column]);
			}
		}

		return $dto;
	}

	/**
	 * A stored flag is either on or off. The domain writes NULL instead of 'N' when the flag is
	 * turned off, so NULL is read as `false` rather than surfaced as an absent value.
	 */
	protected function toBool(mixed $value): bool
	{
		if (is_string($value))
		{
			return $value === 'Y';
		}

		return (bool)$value;
	}
}
