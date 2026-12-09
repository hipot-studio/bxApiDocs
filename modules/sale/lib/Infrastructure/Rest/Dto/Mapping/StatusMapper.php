<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\StatusDto;

/**
 * A row of `StatusTable` to the status of REST V3.
 *
 * A value is given out as stored: a zero sort and an empty color stay what they are rather than
 * becoming `null`, so what a client writes is what it reads back. The flag of the notification is
 * the one value whose form changes, `Y/N` becomes a boolean.
 */
final class StatusMapper extends Mapper
{
	/** DTO property => column of StatusTable */
	public const COLUMN_MAP = [
		'id' => 'ID',
		'type' => 'TYPE',
		'sort' => 'SORT',
		'notify' => 'NOTIFY',
		'color' => 'COLOR',
		'xmlId' => 'XML_ID',
	];

	/** Columns holding a `Y/N` flag. */
	public const BOOLEAN_COLUMNS = ['NOTIFY'];

	private const INTEGER_COLUMNS = ['SORT'];

	/**
	 * @param list<array<string, mixed>> $items rows keyed by column
	 * @param array<int|string, mixed> $fields flat or structured select, empty for every field
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(StatusDto::class);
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
	private function mapRow(array $row, array $fields): StatusDto
	{
		$dto = new StatusDto();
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
