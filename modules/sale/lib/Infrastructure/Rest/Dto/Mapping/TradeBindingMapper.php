<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Mapping;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\TradeBindingDto;

/**
 * A row of `TradingPlatform\OrderTable` to the trade binding of REST V3.
 *
 * A value is given out as stored: an empty text stays empty rather than becoming `null`. The
 * parameters keep the keys the platform stored them with, where V1 turned them into camelCase on the
 * way out. The external code of the platform is read through the reference to the platform.
 */
final class TradeBindingMapper extends Mapper
{
	/** DTO property => column of TradingPlatform\OrderTable, a column of the platform by its reference */
	public const COLUMN_MAP = [
		'id' => 'ID',
		'orderId' => 'ORDER_ID',
		'tradingPlatformId' => 'TRADING_PLATFORM_ID',
		'tradingPlatformXmlId' => 'TRADING_PLATFORM.XML_ID',
		'externalOrderId' => 'EXTERNAL_ORDER_ID',
		'params' => 'PARAMS',
		'xmlId' => 'XML_ID',
	];

	private const INTEGER_COLUMNS = ['ID', 'ORDER_ID', 'TRADING_PLATFORM_ID'];

	/** The serialized column the table unserializes on reading. */
	private const STRUCTURE_COLUMN = 'PARAMS';

	/**
	 * The select that reads every field: a column of the platform comes under an alias, the name V1
	 * gives it, since a row has no key with a dot.
	 *
	 * @return array<int|string, string>
	 */
	public static function getSelect(): array
	{
		$select = [];
		foreach (self::COLUMN_MAP as $column)
		{
			$key = self::getRowKey($column);
			if ($key === $column)
			{
				$select[] = $column;
			}
			else
			{
				$select[$key] = $column;
			}
		}

		return $select;
	}

	/**
	 * @param list<array<string, mixed>> $items rows read with {@see getSelect()}
	 * @param array<int|string, mixed> $fields flat or structured select, empty for every field
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(TradeBindingDto::class);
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
	private function mapRow(array $row, array $fields): TradeBindingDto
	{
		$dto = new TradeBindingDto();
		foreach (self::COLUMN_MAP as $property => $column)
		{
			$key = self::getRowKey($column);
			if (!$this->isSelected($property, $fields) || !array_key_exists($key, $row))
			{
				continue;
			}

			$dto->{$property} = $this->cast($column, $row[$key]);
		}

		return $dto;
	}

	private static function getRowKey(string $column): string
	{
		return str_replace('.', '_', $column);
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

		if (in_array($column, self::INTEGER_COLUMNS, true))
		{
			return (int)$value;
		}

		return (string)$value;
	}
}
