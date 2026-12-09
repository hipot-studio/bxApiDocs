<?php

declare(strict_types=1);

namespace Bitrix\Sale\Infrastructure\Rest\Dto\Mapping\Status;

use Bitrix\Rest\V3\Dto\DtoCollection;
use Bitrix\Rest\V3\Dto\Mapping\Mapper;
use Bitrix\Sale\Infrastructure\Rest\Dto\Status\LangDto;

/**
 * A row of `StatusLangTable` to the language of a status of REST V3.
 *
 * Every column is a text and is given out as stored: an empty description stays empty rather than
 * becoming `null`, so what a client writes is what it reads back.
 */
final class LangMapper extends Mapper
{
	/** DTO property => column of StatusLangTable */
	public const COLUMN_MAP = [
		'statusId' => 'STATUS_ID',
		'lid' => 'LID',
		'name' => 'NAME',
		'description' => 'DESCRIPTION',
	];

	/**
	 * @param list<array<string, mixed>> $items rows keyed by column
	 * @param array<int|string, mixed> $fields flat or structured select, empty for every field
	 */
	public function mapCollection(array $items, array $fields = []): DtoCollection
	{
		$collection = new DtoCollection(LangDto::class);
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
	private function mapRow(array $row, array $fields): LangDto
	{
		$dto = new LangDto();
		foreach (self::COLUMN_MAP as $property => $column)
		{
			if (!$this->isSelected($property, $fields) || !array_key_exists($column, $row))
			{
				continue;
			}

			$dto->{$property} = $row[$column] === null ? null : (string)$row[$column];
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
}
