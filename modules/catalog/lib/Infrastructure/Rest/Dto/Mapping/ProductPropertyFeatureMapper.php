<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyFeatureDto;

/**
 * Maps PropertyFeatureTable rows (entity objects or fetched arrays) to ProductPropertyFeatureDto.
 *
 * Rows are read by their ORM column names only: a column the service did not select leaves the
 * property uninitialized instead of reporting a fabricated null.
 */
final class ProductPropertyFeatureMapper extends AbstractProductPropertyMapper
{
	/** DTO property => ORM column. */
	private const INT_COLUMNS = [
		'id' => 'ID',
		'propertyId' => 'PROPERTY_ID',
	];

	private const STRING_COLUMNS = [
		'moduleId' => 'MODULE_ID',
		'featureId' => 'FEATURE_ID',
	];

	private const IS_ENABLED = 'IS_ENABLED';

	protected function getDtoClass(): string
	{
		return ProductPropertyFeatureDto::class;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function mapItem(array $row, array $fields, bool $emptyFields): ProductPropertyFeatureDto
	{
		$dto = new ProductPropertyFeatureDto();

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

		if ($this->shouldMap('isEnabled', $fields, $emptyFields) && array_key_exists(self::IS_ENABLED, $row))
		{
			$dto->isEnabled = $this->toBool($row[self::IS_ENABLED]);
		}

		return $dto;
	}
}
