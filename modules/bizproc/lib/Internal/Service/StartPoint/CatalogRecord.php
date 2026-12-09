<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Service\StartPoint;

/**
 * The cached catalogue of the start points of the portal: the distinct tuples of the registry of the catalogue
 * and, for each of them, the IDs of its templates. The rights are not applied - the record is the same for every
 * user. Above the limits the record "overflows": it keeps the tuples alone, without the IDs.
 */
final readonly class CatalogRecord
{
	public const TUPLE_FIELDS = ['MODULE_ID', 'ENTITY', 'DOCUMENT_TYPE', 'TRIGGER_TYPE'];

	private const VERSION = 1;

	private const TUPLE_SEPARATOR = "\0";

	/**
	 * @param list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}> $tuples
	 * @param list<list<int>> $templateIds the IDs of the templates of tuples[i] at i; empty when overflowed
	 */
	public function __construct(
		public bool $isOverflow,
		public array $tuples,
		public array $templateIds,
	)
	{
	}

	/**
	 * The record of the pairs of the registry: rows of TEMPLATE_ID and a tuple. Null when the rows are more than
	 * the limit of the pairs (counted before the repeated ones are dropped) or the record outgrows the size limit.
	 *
	 * @param iterable<array<string, mixed>> $rows
	 */
	public static function fromRows(iterable $rows, int $pairLimit, int $sizeLimit): ?self
	{
		$tuples = [];
		$templateIds = [];
		$indexes = [];
		$count = 0;
		foreach ($rows as $row)
		{
			if (++$count > $pairLimit)
			{
				return null;
			}

			$tuple = self::toTuple($row);
			$tupleId = implode(self::TUPLE_SEPARATOR, $tuple);
			if (!isset($indexes[$tupleId]))
			{
				$indexes[$tupleId] = count($tuples);
				$tuples[] = $tuple;
				$templateIds[] = [];
			}

			$templateIds[$indexes[$tupleId]][(int)($row['TEMPLATE_ID'] ?? 0)] = true;
		}

		$record = new self(
			false,
			$tuples,
			array_map(static fn(array $ids): array => array_keys($ids), $templateIds),
		);

		return $record->estimateSize() > $sizeLimit ? null : $record;
	}

	/**
	 * @param list<array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}> $tuples
	 */
	public static function overflow(array $tuples): self
	{
		return new self(true, array_values(array_map(self::toTuple(...), $tuples)), []);
	}

	/**
	 * @return array{v: int, overflow: bool, tuples: list<array<string, string>>, ids: list<list<int>>}
	 */
	public function toArray(): array
	{
		return [
			'v' => self::VERSION,
			'overflow' => $this->isOverflow,
			'tuples' => $this->tuples,
			'ids' => $this->templateIds,
		];
	}

	/** The record a cached value holds; null for a value of a foreign shape or version. */
	public static function fromArray(mixed $value): ?self
	{
		if (
			!is_array($value)
			|| ($value['v'] ?? null) !== self::VERSION
			|| !is_bool($value['overflow'] ?? null)
			|| !is_array($value['tuples'] ?? null)
			|| !array_is_list($value['tuples'])
			|| !is_array($value['ids'] ?? null)
			|| !array_is_list($value['ids'])
		)
		{
			return null;
		}

		foreach ($value['tuples'] as $tuple)
		{
			if (!self::isTuple($tuple))
			{
				return null;
			}
		}

		$expectedIdLists = $value['overflow'] ? 0 : count($value['tuples']);
		if (count($value['ids']) !== $expectedIdLists)
		{
			return null;
		}

		foreach ($value['ids'] as $ids)
		{
			if (!is_array($ids) || !array_is_list($ids))
			{
				return null;
			}

			foreach ($ids as $id)
			{
				if (!is_int($id))
				{
					return null;
				}
			}
		}

		return new self($value['overflow'], $value['tuples'], $value['ids']);
	}

	/** The size of the serialized record in bytes: the cache stores it serialized. */
	public function estimateSize(): int
	{
		return strlen(serialize($this->toArray()));
	}

	private static function isTuple(mixed $tuple): bool
	{
		if (!is_array($tuple) || array_keys($tuple) !== self::TUPLE_FIELDS)
		{
			return false;
		}

		foreach ($tuple as $field)
		{
			if (!is_string($field))
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{MODULE_ID: string, ENTITY: string, DOCUMENT_TYPE: string, TRIGGER_TYPE: string}
	 */
	private static function toTuple(array $row): array
	{
		$tuple = [];
		foreach (self::TUPLE_FIELDS as $field)
		{
			$tuple[$field] = (string)($row[$field] ?? '');
		}

		return $tuple;
	}
}
