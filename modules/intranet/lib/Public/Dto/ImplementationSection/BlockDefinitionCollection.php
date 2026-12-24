<?php

declare(strict_types=1);

namespace Bitrix\Intranet\Public\Dto\ImplementationSection;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

/** @implements IteratorAggregate<int, BlockDefinition> */
class BlockDefinitionCollection implements IteratorAggregate, Countable
{
	/** @var list<BlockDefinition> */
	private array $items = [];

	public function __construct(BlockDefinition ...$items)
	{
		foreach ($items as $item)
		{
			$this->add($item);
		}
	}

	public function add(BlockDefinition $block): void
	{
		$this->items[] = $block;
	}

	/** @return Traversable<int, BlockDefinition> */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->items);
	}

	public function count(): int
	{
		return count($this->items);
	}
}
