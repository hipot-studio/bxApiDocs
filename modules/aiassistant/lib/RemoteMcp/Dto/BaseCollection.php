<?php

declare(strict_types=1);

namespace Bitrix\AiAssistant\RemoteMcp\Dto;

/**
 * Base collection class for holding DTO objects
 * Provides common functionality for all collection types
 */
abstract class BaseCollection implements \Countable, \Iterator, \ArrayAccess, \JsonSerializable
{
	/**
	 * @var array
	 */
	protected array $items = [];

	/**
	 * Create collection from array of data
	 */
	abstract public static function createFromArray(array $data);

	/**
	 * Add an item to the collection
	 */
	public function add(mixed $item): static
	{
		$newItems = $this->items;
		$newItems[] = $item;
		return $this->createNew(...$newItems);
	}

	/**
	 * Get all items as array
	 */
	abstract public function toArray(): array;

	/**
	 * Filter items by callback
	 */
	public function filter(callable $callback): static
	{
		$filteredItems = array_filter($this->items, $callback);
		return $this->createNew(...$filteredItems);
	}

	/**
	 * Map items using callback
	 */
	public function map(callable $callback): array
	{
		return array_map($callback, $this->items);
	}

	/**
	 * Get first item
	 */
	public function first(): mixed
	{
		return $this->items[0] ?? null;
	}

	/**
	 * Get last item
	 */
	public function last(): mixed
	{
		return $this->items[count($this->items) - 1] ?? null;
	}

	/**
	 * Check if collection is empty
	 */
	public function isEmpty(): bool
	{
		return empty($this->items);
	}

	/**
	 * Check if collection has items
	 */
	public function isNotEmpty(): bool
	{
		return !$this->isEmpty();
	}

	/**
	 * Get unique values by callback
	 */
	public function unique(callable $callback): array
	{
		$values = $this->map($callback);
		return array_unique($values);
	}

	/**
	 * Create new instance with items
	 */
	abstract protected function createNew(mixed ...$items): static;

	// Countable implementation
	public function count(): int
	{
		return count($this->items);
	}

	// Iterator implementation
	public function current(): mixed
	{
		return current($this->items);
	}

	public function next(): void
	{
		next($this->items);
	}

	public function key(): int
	{
		return key($this->items);
	}

	public function valid(): bool
	{
		return key($this->items) !== null;
	}

	public function rewind(): void
	{
		reset($this->items);
	}

	// ArrayAccess implementation
	public function offsetExists(mixed $offset): bool
	{
		return isset($this->items[$offset]);
	}

	public function offsetGet(mixed $offset): mixed
	{
		return $this->items[$offset] ?? null;
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		if ($offset === null)
		{
			$this->items[] = $value;
		}
		else
		{
			$this->items[$offset] = $value;
		}
	}

	public function offsetUnset(mixed $offset): void
	{
		unset($this->items[$offset]);
	}

	public function jsonSerialize(): mixed
	{
		return $this->toArray();
	}
}
