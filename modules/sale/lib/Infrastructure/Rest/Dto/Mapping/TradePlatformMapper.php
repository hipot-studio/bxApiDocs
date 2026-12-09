<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\TradePlatformDto;

/**
 * A row of `TradingPlatformTable` to the trading platform of REST V3.
 *
 * A value is given out as stored: an empty text stays empty rather than becoming `null`. The flag
 * of the activity becomes a boolean, and the settings keep the keys the platform stored them with,
 * where V1 turned them into camelCase on the way out.
 */
final class TradePlatformMapper extends Mapper
{
	/** DTO property => column of TradingPlatformTable */
	public const COLUMN_MAP = [
		'id' => 'ID',
		'code' => 'CODE',
		'active' => 'ACTIVE',
		'name' => 'NAME',
		'description' => 'DESCRIPTION',
		'settings' => 'SETTINGS',
		'catalogSectionTabClassName' => 'CATALOG_SECTION_TAB_CLASS_NAME',
		'class' => 'CLASS',
		'xmlId' => 'XML_ID',
	];

	/** Columns holding a `Y/N` flag. */
	public const BOOLEAN_COLUMNS = ['ACTIVE'];

	private const INTEGER_COLUMNS = ['ID'];

	/** The serialized column the table unserializes on reading. */
	private const STRUCTURE_COLUMN = 'SETTINGS';

	/**
	 * @param list<array<string, mixed>> $items rows keyed by column
	 * @param array<int|string, mixed> $fields flat or structured select, empty for every field
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(TradePlatformDto::class);
		foreach ($items as $item)
		{
			if (is_array($item))
			{
				$collection->add($this->mapRow($item, $fields));
			}
		}

		return $collection;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<int|string, mixed> $fields
	 */
	private function mapRow(array $row, array $fields): TradePlatformDto
	{
		$dto = new TradePlatformDto();
		foreach (self::COLUMN_MAP as $property => $column)
		{
			if (!$this->isSelected($property, $fields) || !array_key_exists($column, $row))
			{
				continue;
			}

			$dto->{$property} = $this->cast($column, $row[$column]);
		}

		return $dto;
	}

	/**
	 * @param array<int|string, mixed> $fields
	 */
	private function isSelected(string $property, array $fields): bool
	{
		return $fields === []
			|| in_array($property, $fields, true)
			|| array_key_exists($property, $fields)
		;
	}

	private function cast(string $column, mixed $value): mixed
	{
		if ($value === null)
		{
			return null;
		}

		if ($column === self::STRUCTURE_COLUMN)
		{
			// A value the table could not unserialize comes as `false`: there is nothing to give out.
			return is_string($value) || is_array($value) ? $value : null;
		}

		if (in_array($column, self::BOOLEAN_COLUMNS, true))
		{
			return is_bool($value) ? $value : strtoupper((string)$value) === 'Y';
		}

		if (in_array($column, self::INTEGER_COLUMNS, true))
		{
			return (int)$value;
		}

		return (string)$value;
	}
}
