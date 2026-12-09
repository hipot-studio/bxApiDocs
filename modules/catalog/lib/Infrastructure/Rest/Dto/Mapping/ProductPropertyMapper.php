<?php

declare(strict_types=1);

namespace Bitrix\Catalog\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Catalog\Infrastructure\Rest\Dto\ProductPropertyDto;
use Bitrix\Main\Type\DateTime;

/**
 * Maps PropertyTable rows (entity objects or fetched arrays) to ProductPropertyDto.
 *
 * Rows are read by their ORM column names only: a column the service did not select leaves the
 * property uninitialized instead of reporting a fabricated null.
 */
final class ProductPropertyMapper extends AbstractProductPropertyMapper
{
	private const CONTROL_ID_PREFIX = 'PROPERTY_';

	/** DTO property => ORM column. */
	private const INT_COLUMNS = [
		'id' => 'ID',
		'iblockId' => 'IBLOCK_ID',
		'sort' => 'SORT',
		'rowCount' => 'ROW_COUNT',
		'colCount' => 'COL_COUNT',
		'multipleCnt' => 'MULTIPLE_CNT',
		'linkIblockId' => 'LINK_IBLOCK_ID',
	];

	private const STRING_COLUMNS = [
		'name' => 'NAME',
		'code' => 'CODE',
		'defaultValue' => 'DEFAULT_VALUE',
		'propertyType' => 'PROPERTY_TYPE',
		'userType' => 'USER_TYPE',
		'listType' => 'LIST_TYPE',
		'xmlId' => 'XML_ID',
		'fileType' => 'FILE_TYPE',
		'hint' => 'HINT',
	];

	private const BOOL_COLUMNS = [
		'active' => 'ACTIVE',
		'multiple' => 'MULTIPLE',
		'withDescription' => 'WITH_DESCRIPTION',
		'searchable' => 'SEARCHABLE',
		'filtrable' => 'FILTRABLE',
		'isRequired' => 'IS_REQUIRED',
	];

	private const TIMESTAMP_X = 'TIMESTAMP_X';

	private const USER_TYPE_SETTINGS = 'USER_TYPE_SETTINGS_LIST';

	protected function getDtoClass(): string
	{
		return ProductPropertyDto::class;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>|array<string, mixed> $fields
	 */
	protected function mapItem(array $row, array $fields, bool $emptyFields): ProductPropertyDto
	{
		$dto = new ProductPropertyDto();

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

		if ($this->shouldMap('timestampX', $fields, $emptyFields) && array_key_exists(self::TIMESTAMP_X, $row))
		{
			$value = $row[self::TIMESTAMP_X];
			$dto->timestampX = $value instanceof DateTime ? $value : null;
		}

		if ($this->shouldMap('userTypeSettings', $fields, $emptyFields) && array_key_exists(self::USER_TYPE_SETTINGS, $row))
		{
			$value = $row[self::USER_TYPE_SETTINGS];
			$dto->userTypeSettings = is_array($value) ? $value : null;
		}

		if ($this->shouldMap('controlId', $fields, $emptyFields) && array_key_exists('ID', $row))
		{
			$dto->controlId = self::CONTROL_ID_PREFIX . (int)$row['ID'];
		}

		return $dto;
	}
}
