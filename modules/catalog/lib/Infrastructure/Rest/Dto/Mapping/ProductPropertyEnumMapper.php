<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyEnumDto;

/**
 * Maps PropertyEnumerationTable rows (entity objects or fetched arrays) to ProductPropertyEnumDto.
 *
 * Rows are read by their ORM column names only: a column the service did not select leaves the
 * property uninitialized instead of reporting a fabricated null.
 */
final class ProductPropertyEnumMapper extends AbstractProductPropertyMapper
{
	/** DTO property => ORM column. */
	private const INT_COLUMNS = [
		'id' => 'ID',
		'propertyId' => 'PROPERTY_ID',
		'sort' => 'SORT',
	];

	private const STRING_COLUMNS = [
		'value' => 'VALUE',
		'xmlId' => 'XML_ID',
	];

	private const DEF = 'DEF';

	protected function getDtoClass(): string
	{
		return ProductPropertyEnumDto::class;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function mapItem(array $row, array $fields, bool $emptyFields): ProductPropertyEnumDto
	{
		$dto = new ProductPropertyEnumDto();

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

		if ($this->shouldMap('def', $fields, $emptyFields) && array_key_exists(self::DEF, $row))
		{
			$dto->def = $this->toBool($row[self::DEF]);
		}

		return $dto;
	}
}
