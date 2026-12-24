<?php

namespace Bitrix\AiAssistant\Core\Message;

use ArrayIterator;
use Bitrix\AiAssistant\Core\Dto\MessageDto;
use Countable;
use Iterator;
use JsonSerializable;

class MessageCollection implements Iterator, Countable, JsonSerializable
{
	private array $items;
	/** @var ArrayIterator<MessageDto> */
	private ArrayIterator $iterator;

	public function __construct( ...$items)
	{
		$this->items = $items;
		$this->iterator = new ArrayIterator($this->items);
	}

	public function add(MessageDto $item): static
	{
		$this->items[] = $item;

		return $this;
	}

	public function clear(): static
	{
		$this->items = [];

		return $this;
	}

	public function toArray(): array
	{
		return $this->items;
	}

	public function jsonSerialize(): array
	{
		return $this->items;
	}

	public function current(): ?MessageDto
	{
		return $this->iterator->current();
	}

	public function next(): void
	{
		$this->iterator->next();
	}

	public function key(): int
	{
		return $this->iterator->key();
	}

	public function valid(): bool
	{
		return $this->iterator->valid();
	}

	public function rewind(): void
	{
		$this->iterator = new ArrayIterator($this->items);
	}

	public function count(): int
	{
		return count($this->items);
	}

	public function isEmpty(): bool
	{
		return empty($this->items);
	}

	public function getFirst(): ?MessageDto
	{
		return $this->items[0] ?? null;
	}

	public function findFirst(\Closure $rule): ?MessageDto
	{
		foreach ($this as $item)
		{
			if ($rule($item))
			{
				return $item;
			}
		}

		return null;
	}
}