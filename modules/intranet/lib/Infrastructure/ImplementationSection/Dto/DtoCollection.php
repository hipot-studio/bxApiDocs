<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Infrastructure\ImplementationSection\Dto;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\ArgumentTypeException;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;

/**
 * @template T of Dto
 * @implements IteratorAggregate<int, T>
 */
class DtoCollection implements IteratorAggregate, Countable, JsonSerializable
{
	/** @var list<T> */
	private readonly array $items;

	/**
	 * @param class-string<T> $itemClass
	 * @param T ...$items
	 */
	public function __construct(private readonly string $itemClass, Dto ...$items)
	{
		if (!is_a($itemClass, Dto::class, true))
		{
			throw new ArgumentException('A DTO class is required.', 'itemClass');
		}

		$validatedItems = [];

		foreach ($items as $item)
		{
			if (!$item instanceof $itemClass)
			{
				throw new ArgumentTypeException('items', $itemClass);
			}

			$validatedItems[] = $item;
		}

		$this->items = $validatedItems;
	}

	/** @param class-string<Dto> $itemClass */
	public function assertType(string $itemClass): void
	{
		if (!is_a($this->itemClass, $itemClass, true))
		{
			throw new ArgumentTypeException('collection', $itemClass);
		}
	}

	/** @return ArrayIterator<int, T> */
	public function getIterator(): ArrayIterator
	{
		return new ArrayIterator($this->items);
	}

	public function count(): int
	{
		return count($this->items);
	}

	/** @return list<T> */
	public function jsonSerialize(): array
	{
		return $this->items;
	}
}
